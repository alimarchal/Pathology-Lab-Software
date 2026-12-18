<?php

namespace App\Support\Install;

use Dotenv\Dotenv;
use InvalidArgumentException;
use RuntimeException;

/**
 * Reads and updates a .env file without ever shelling out. Comments and unrelated lines are kept; only the keys given are changed.
 * Values are quoted and escaped so that phpdotenv (what Laravel uses) reads back exactly what was written, whatever the value contains.
 * The file is replaced atomically and gets mode 0640.
 */
final class EnvWriter
{
    public function __construct(private readonly string $path) {}

    public static function default(): self
    {
        return new self(InstallPaths::env());
    }

    public function exists(): bool
    {
        return is_file($this->path);
    }

    /** @return array<string, string|null> */
    public function all(): array
    {
        if (! $this->exists()) {
            return [];
        }

        return Dotenv::parse((string) file_get_contents($this->path));
    }

    public function get(string $key, ?string $default = null): ?string
    {
        return $this->all()[$key] ?? $default;
    }

    /** Escape one value for a .env line. Newlines and NUL are refused (they cannot be represented safely). */
    public static function encode(string $value): string
    {
        if (preg_match('/[\x00\r\n]/', $value) === 1) {
            throw new InvalidArgumentException('A configuration value may not contain line breaks or NUL bytes.');
        }

        if ($value === '') {
            return '';
        }

        if (preg_match('/^[A-Za-z0-9_.\-\/:@,+=]+$/', $value) === 1) {
            return $value;
        }

        return '"'.str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value).'"';
    }

    /** @param array<string, string|int|bool|null> $pairs */
    public function set(array $pairs): void
    {
        $lines = $this->exists() ? preg_split('/\r\n|\n|\r/', (string) file_get_contents($this->path)) : [];
        if ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        foreach ($pairs as $key => $value) {
            if (preg_match('/^[A-Z][A-Z0-9_]*$/', (string) $key) !== 1) {
                throw new InvalidArgumentException("Invalid environment key [{$key}].");
            }

            $text = is_bool($value) ? ($value ? 'true' : 'false') : (string) ($value ?? '');
            $line = $key.'='.self::encode($text);
            $done = false;

            foreach ($lines as $i => $existing) {
                if (preg_match('/^\s*(?:export\s+)?'.preg_quote((string) $key, '/').'\s*=/', $existing) === 1) {
                    if (! $done) {
                        $lines[$i] = $line;
                        $done = true;
                    } else {
                        unset($lines[$i]); // a duplicate definition would shadow ours
                    }
                }
            }

            if (! $done) {
                $lines[] = $line;
            }
        }

        $this->write(implode("\n", array_values($lines))."\n");
    }

    private function write(string $content): void
    {
        if (is_file($this->path) && @file_get_contents($this->path) === $content) {
            return; // unchanged: leave the file alone (a changed .env makes `artisan serve` restart itself)
        }
        $dir = dirname($this->path);
        if (! is_dir($dir) || ! is_writable($dir) || (is_file($this->path) && ! is_writable($this->path))) {
            throw new RuntimeException('The .env file or its folder is not writable. Make it writable by the web server user and try again.');
        }

        $tmp = $this->path.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (file_put_contents($tmp, $content, LOCK_EX) === false) {
            throw new RuntimeException('Could not write the .env file.');
        }
        @chmod($tmp, 0640);
        if (! @rename($tmp, $this->path)) {
            // some shared hosts forbid rename over an existing file: fall back to an in-place write
            $ok = file_put_contents($this->path, $content, LOCK_EX) !== false;
            @unlink($tmp);
            if (! $ok) {
                throw new RuntimeException('Could not write the .env file.');
            }
        }
        @chmod($this->path, 0640);
        clearstatcache(true, $this->path);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($this->path, true);
        }
    }
}
