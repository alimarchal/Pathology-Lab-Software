<?php

namespace App\Services\Ops;

use PDO;
use Pdo\Mysql;
use RuntimeException;
use Symfony\Component\Process\Process;

/** PgTools for an installation on MariaDB: mariadb-dump and the mariadb client. The password travels in MYSQL_PWD, never on the command line. */
class MariaDbTools extends PgTools
{
    /** Newer names first; older servers and MySQL packages only have the second. */
    private const PROGRAMS = ['dump' => ['mariadb-dump', 'mysqldump'], 'client' => ['mariadb', 'mysql']];

    public function env(): array
    {
        return array_filter(['MYSQL_PWD' => (string) ($this->connection['password'] ?? '')], fn ($v) => $v !== '');
    }

    public function binary(string $tool): string
    {
        $dirs = array_filter([rtrim((string) config('backup.mariadb_bin_dir'), '/'), ...explode(':', (string) getenv('PATH')), '/opt/homebrew/bin', '/Applications/XAMPP/xamppfiles/bin']);
        foreach (self::PROGRAMS[$tool] as $name) {
            foreach ($dirs as $dir) {
                if (is_executable("{$dir}/{$name}")) {
                    return "{$dir}/{$name}";
                }
            }
        }

        return self::PROGRAMS[$tool][0];
    }

    public function assertAvailable(string $for): void
    {
        $tool = $for === 'dump' ? 'dump' : 'client';
        if (! $this->available($tool)) {
            throw new RuntimeException(self::PROGRAMS[$tool][0].' was not found. Install the MariaDB client programs or set LAB_MARIADB_BIN_DIR to their folder.');
        }
    }

    public function dump(string $file, callable $count): array
    {
        // The dump is one consistent snapshot but cannot share it with us, so the counts are taken on both sides of it and must agree.
        for ($try = 1; ; $try++) {
            $pdo = $this->pdo($this->database());
            $before = $count($pdo);
            $this->runOrFail('dump', [...$this->login(), '--single-transaction', '--quick', '--skip-lock-tables', '--hex-blob', '--default-character-set=utf8mb4', '--result-file='.$file, $this->database()]);
            if ($count($pdo) === $before) {
                $this->dropDefiners($file);

                return ['file' => $file, 'counts' => $before, 'server_version' => 'MariaDB '.$pdo->query('SELECT version()')->fetchColumn()];
            }
            if ($try === 5) {
                throw new RuntimeException('The database was too busy for a consistent backup. Try again at a quieter moment.');
            }
        }
    }

    /**
     * Every trigger in a dump names the user who created it, and on a server without that user the first save would fail. Without the clause a
     * trigger belongs to whoever restores it. Only the line that begins a trigger is touched, never data.
     */
    private function dropDefiners(string $file): void
    {
        $in = fopen($file, 'rb');
        $out = fopen($file.'.tmp', 'wb');
        chmod($file.'.tmp', 0600);
        $lineStart = true;
        while (($part = fgets($in, 1 << 20)) !== false) {
            if ($lineStart && str_starts_with($part, '/*!50003 CREATE')) {
                $part = preg_replace('#/\*!500\d\d DEFINER=.*?\*/ #', '', $part, 1);
            }
            fwrite($out, $part);
            $lineStart = str_ends_with($part, "\n");
        }
        fclose($in);
        fclose($out);
        rename($file.'.tmp', $file);
    }

    public function restore(string $file, string $database, bool $replace): void
    {
        // the dump drops and recreates every table itself, so $replace needs nothing extra
        $process = Process::fromShellCommandline(escapeshellarg($this->binary('client')).' '.implode(' ', array_map(escapeshellarg(...), [...$this->login(), '--binary-mode', '--default-character-set=utf8mb4', $database])).' < '.escapeshellarg($file), null, $this->env());
        $process->setTimeout((float) config('backup.process_timeout', 7200))->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Loading the dump failed: '.self::clean($process->getErrorOutput()));
        }
    }

    public function rows(PDO $pdo, string $table): ?int
    {
        self::assertDatabaseName($table);

        return $pdo->query("SHOW TABLES LIKE '{$table}'")->fetchColumn() === false ? null : (int) $pdo->query("SELECT count(*) FROM `{$table}`")->fetchColumn();
    }

    /** @param  string  $database  empty: no database, for CREATE and DROP DATABASE */
    public function pdo(string $database = ''): PDO
    {
        $c = $this->connection;
        $where = empty($c['unix_socket']) ? "host={$c['host']};port={$c['port']}" : "unix_socket={$c['unix_socket']}";

        return new PDO("mysql:{$where};charset=utf8mb4".($database === '' ? '' : ";dbname={$database}"), $c['username'] ?? null, $c['password'] ?? null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION] + ($this->certificate() === null ? [] : [Mysql::ATTR_SSL_CA => $this->certificate()]));
    }

    public function databaseExists(string $name): bool
    {
        return $this->pdo()->query('SELECT 1 FROM information_schema.schemata WHERE schema_name = '.$this->pdo()->quote($name))->fetchColumn() !== false;
    }

    public function createDatabase(string $name): void
    {
        self::assertDatabaseName($name);
        if ($this->databaseExists($name)) {
            throw new RuntimeException("Database [{$name}] already exists. Pick another name or drop it yourself first: nothing is overwritten.");
        }
        $this->pdo()->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin");
    }

    public function dropDatabase(string $name): void
    {
        self::assertDatabaseName($name);
        if ($name === $this->database()) {
            throw new RuntimeException('Refusing to drop the live database.');
        }
        $this->pdo()->exec("DROP DATABASE IF EXISTS `{$name}`");
    }

    /** The application's own TLS setting (MYSQL_ATTR_SSL_CA): a backup must not travel less protected than the application's queries. */
    private function certificate(): ?string
    {
        return ($this->connection['options'][Mysql::ATTR_SSL_CA] ?? null) ?: null;
    }

    /** @return list<string> */
    private function login(): array
    {
        $c = $this->connection;

        return ['--user='.($c['username'] ?? ''), ...(empty($c['unix_socket']) ? ['--host='.$c['host'], '--port='.$c['port'], '--protocol=TCP'] : ['--socket='.$c['unix_socket']]), ...($this->certificate() === null ? [] : ['--ssl-ca='.$this->certificate(), '--ssl-verify-server-cert'])];
    }
}
