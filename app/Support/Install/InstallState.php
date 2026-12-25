<?php

namespace App\Support\Install;

use Illuminate\Support\Facades\Log;
use PDO;
use Throwable;

/**
 * Is this server installed? A lock file (storage/app/installed.json) says yes. Once it exists the answer is memoised for the life of
 * the PHP process, so the installed hot path costs one static read. The installer middleware, the routes and the CLI all ask here.
 *
 * Servers that were set up before the installer existed have no lock file: if the configured database already holds a company (or a
 * migrated schema in a local environment) the lock is written automatically ("adopted") so nothing locks them out or redirects them.
 */
final class InstallState
{
    private static ?bool $installed = null;

    public static function flush(): void
    {
        self::$installed = null;
    }

    public static function isInstalled(): bool
    {
        if (self::$installed === true) {
            return true;
        }

        // The existing automated suite runs on a migrated database: APP_ENV=testing behaves as installed (the installer tests opt out).
        if (app()->environment('testing') && ! config('install.enforce_in_testing')) {
            return self::$installed = true;
        }

        if (self::lockData() !== null) {
            return self::$installed = true;
        }

        if (self::adoptExisting()) {
            return self::$installed = true;
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    public static function lockData(): ?array
    {
        $file = InstallPaths::lock();
        if (! is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) && isset($data['installed_at']) ? $data : null;
    }

    /** @param array<string, mixed> $data */
    public static function writeLock(array $data): void
    {
        $file = InstallPaths::lock();
        @mkdir(dirname($file), 0775, true);
        $payload = ['version' => config('install.version'), 'installed_at' => now()->toIso8601String()] + $data;
        $tmp = $file.'.tmp';
        file_put_contents($tmp, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
        @chmod($tmp, 0640);
        rename($tmp, $file);
        self::$installed = true;
    }

    /** A database that already has a company was installed some other way: record that instead of sending everyone to /install. */
    private static function adoptExisting(): bool
    {
        // an installation in progress (wizard state present) is never "adopted": it must be finished through the wizard
        if (is_file(InstallPaths::state())) {
            return false;
        }

        try {
            $cfg = config('database.connections.'.config('database.default'));
            if (! is_array($cfg) || ! in_array($cfg['driver'] ?? '', ['pgsql', 'mariadb'], true) || empty($cfg['database']) || empty($cfg['host'])) {
                return false;
            }
            $mariaDb = $cfg['driver'] === 'mariadb';
            $pdo = new PDO(
                $mariaDb ? sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'] ?? 3306, $cfg['database'])
                    : sprintf('pgsql:host=%s;port=%s;dbname=%s;connect_timeout=2', $cfg['host'], $cfg['port'] ?? 5432, $cfg['database']),
                (string) ($cfg['username'] ?? ''),
                (string) ($cfg['password'] ?? ''),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 2],
            );
            $exists = fn (string $table) => (bool) $pdo->query('SELECT count(*) FROM information_schema.tables WHERE table_schema = '.($mariaDb ? 'database()' : "'public'")." AND table_name = '{$table}'")->fetchColumn();
            if (! $exists('companies')) {
                return false;
            }
            $adopt = (bool) $pdo->query('SELECT EXISTS (SELECT 1 FROM companies)')->fetchColumn();
            if (! $adopt && app()->environment('local')) {
                $adopt = $exists('migrations') && (bool) $pdo->query('SELECT EXISTS (SELECT 1 FROM migrations)')->fetchColumn();
            }
            if (! $adopt) {
                return false;
            }
            self::writeLock(['adopted' => true, 'note' => 'An existing installation was detected, so the installer was locked.']);

            return true;
        } catch (Throwable $e) {
            Log::debug('install.adopt_skipped', ['reason' => get_class($e)]);

            return false;
        }
    }
}
