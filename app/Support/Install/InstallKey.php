<?php

namespace App\Support\Install;

/** The one-time install key: a fresh server's /install can only be used by someone who can read the server's files (or run artisan). */
final class InstallKey
{
    /** Required unless APP_ENV=local or INSTALL_OPEN=true. */
    public static function required(): bool
    {
        if (config('install.open') || app()->environment('local')) {
            return false;
        }

        return true;
    }

    /** The key, created on first use (file mode 0600). */
    public static function current(): string
    {
        $file = InstallPaths::key();
        $existing = is_file($file) ? trim((string) @file_get_contents($file)) : '';
        if ($existing !== '') {
            return $existing;
        }

        $raw = strtoupper(bin2hex(random_bytes(10))); // 80 bits
        $key = implode('-', str_split($raw, 5));
        @mkdir(dirname($file), 0775, true);
        file_put_contents($file, $key."\n", LOCK_EX);
        @chmod($file, 0600);

        return $key;
    }

    public static function matches(string $given): bool
    {
        $normalise = static fn (string $v): string => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $v) ?? '');

        return hash_equals($normalise(self::current()), $normalise($given)) && $normalise($given) !== '';
    }

    public static function forget(): void
    {
        @unlink(InstallPaths::key());
    }
}
