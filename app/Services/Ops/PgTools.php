<?php

namespace App\Services\Ops;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * pg_dump / pg_restore / psql as child processes. The database password travels in the child's environment (PGPASSWORD), never on the
 * command line, so it cannot be read from `ps`. The binaries must be at least as new as the server: they are looked up by the server's
 * major version first (/usr/lib/postgresql/<major>/bin), then PATH.
 */
class PgTools
{
    /** @param  array<string, mixed>  $connection  a config('database.connections.*') entry */
    public function __construct(private readonly array $connection, private readonly ?int $serverMajor = null) {}

    public static function forDefault(?int $serverMajor = null): self
    {
        return new self(config('database.connections.'.config('database.default')), $serverMajor);
    }

    public function withDatabase(string $database): self
    {
        return new self(['database' => $database] + $this->connection, $this->serverMajor);
    }

    public function database(): string
    {
        return (string) $this->connection['database'];
    }

    /** @return array<string, string> environment for the child process */
    public function env(): array
    {
        $c = $this->connection;

        return array_filter([
            'PGPASSWORD' => (string) ($c['password'] ?? ''),
            'PGHOST' => (string) ($c['host'] ?? '127.0.0.1'),
            'PGPORT' => (string) ($c['port'] ?? 5432),
            'PGUSER' => (string) ($c['username'] ?? ''),
            'PGSSLMODE' => (string) ($c['sslmode'] ?? ''),
            'PGCLIENTENCODING' => 'UTF8',
        ], fn ($v) => $v !== '');
    }

    public function binary(string $tool): string
    {
        $configured = config('backup.'.$tool);
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $dirs = [];
        if (is_string(config('backup.pg_bin_dir')) && config('backup.pg_bin_dir') !== '') {
            $dirs[] = rtrim(config('backup.pg_bin_dir'), '/');
        }
        if ($this->serverMajor !== null) {
            $dirs[] = "/usr/lib/postgresql/{$this->serverMajor}/bin";
            $dirs[] = "/usr/pgsql-{$this->serverMajor}/bin";
            $dirs[] = "/opt/homebrew/opt/postgresql@{$this->serverMajor}/bin";
        }
        foreach ($dirs as $dir) {
            if (is_executable("{$dir}/{$tool}")) {
                return "{$dir}/{$tool}";
            }
        }

        return $tool; // PATH
    }

    public function available(string $tool): bool
    {
        $bin = $this->binary($tool);
        if (str_contains($bin, '/')) {
            return is_executable($bin);
        }
        $p = new Process(['sh', '-c', 'command -v '.escapeshellarg($bin)]);
        $p->run();

        return $p->isSuccessful();
    }

    /**
     * @param  list<string>  $args
     * @return Process the finished process (check ->isSuccessful())
     */
    public function run(string $tool, array $args, ?string $input = null): Process
    {
        $p = new Process([$this->binary($tool), ...$args], null, $this->env(), $input, (float) config('backup.process_timeout', 7200));
        $p->run();

        return $p;
    }

    /** @param list<string> $args */
    public function runOrFail(string $tool, array $args): Process
    {
        $p = $this->run($tool, $args);
        if (! $p->isSuccessful()) {
            throw new RuntimeException("{$tool} failed (exit {$p->getExitCode()}): ".self::clean($p->getErrorOutput() ?: $p->getOutput()));
        }

        return $p;
    }

    /** Last lines of tool output, with the password scrubbed in case a tool echoes the connection. */
    public static function clean(string $text): string
    {
        $pw = (string) (config('database.connections.'.config('database.default').'.password') ?? '');
        if ($pw !== '') {
            $text = str_replace($pw, '***', $text);
        }

        return mb_substr(trim(implode("\n", array_slice(explode("\n", trim($text)), -8))), 0, 1500);
    }

    /** A plain PDO connection (default: the maintenance database `postgres`, for CREATE/DROP DATABASE). */
    public function pdo(string $database = 'postgres'): \PDO
    {
        $c = $this->connection;
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'] ?? '127.0.0.1', $c['port'] ?? 5432, $database);
        if (! empty($c['sslmode'])) {
            $dsn .= ';sslmode='.$c['sslmode'];
        }

        return new \PDO($dsn, $c['username'] ?? null, $c['password'] ?? null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    public static function assertDatabaseName(string $name): void
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $name)) {
            throw new RuntimeException("Database name [{$name}] must be letters, digits and underscores (max 63), starting with a letter or underscore.");
        }
    }

    public function createDatabase(string $name): void
    {
        self::assertDatabaseName($name);
        $pdo = $this->pdo();
        $exists = $pdo->query('SELECT 1 FROM pg_database WHERE datname = '.$pdo->quote($name))->fetchColumn();
        if ($exists) {
            throw new RuntimeException("Database [{$name}] already exists. Pick another name or drop it yourself first: nothing is overwritten.");
        }
        $pdo->exec('CREATE DATABASE "'.$name."\" ENCODING 'UTF8' TEMPLATE template0");
    }

    public function dropDatabase(string $name): void
    {
        self::assertDatabaseName($name);
        if ($name === $this->database()) {
            throw new RuntimeException('Refusing to drop the live database.');
        }
        $this->pdo()->exec('DROP DATABASE IF EXISTS "'.$name.'" WITH (FORCE)');
    }
}
