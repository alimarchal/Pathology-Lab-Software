<?php

namespace App\Support\Install;

use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/**
 * Tests a PostgreSQL connection for the installer. It connects ONLY to the host the person typed (hostname or IP, port 1-65535),
 * with a 4 second timeout, and never follows redirects or URLs: it cannot be used to scan or reach anything else.
 * The password is used for the connection and never returned, logged or stored in the wizard state.
 */
final class DatabaseProbe
{
    private const TIMEOUT = 4;

    /** @param array{host: string, port: int|string, database: string, username: string, password: string} $c */
    public function __construct(private readonly array $c)
    {
        if (preg_match('/^[A-Za-z0-9]([A-Za-z0-9.\-]{0,251}[A-Za-z0-9])?$|^[0-9a-fA-F:]+$/', $c['host']) !== 1) {
            throw new InvalidArgumentException('The host must be a plain host name or IP address (no http://, paths or spaces).');
        }
        if ((int) $c['port'] < 1 || (int) $c['port'] > 65535) {
            throw new InvalidArgumentException('The port must be between 1 and 65535.');
        }
        if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9_\-]{0,62}$/', $c['database']) !== 1) {
            throw new InvalidArgumentException('The database name may only contain letters, numbers, underscore and dash (max 63).');
        }
        if ($c['username'] === '' || preg_match('/[\x00-\x1f;=\' ]/', $c['username']) === 1 || preg_match('/[\x00]/', $c['password']) === 1) {
            throw new InvalidArgumentException('The user name or password contains characters that are not allowed.');
        }
    }

    /**
     * @return array{ok: bool, state: 'ready'|'missing_database'|'failed', can_create: bool, checks: list<array{key: string, label: string, status: string, detail: string, fix: string|null}>, server_version: string|null, error: string|null}
     */
    public function test(): array
    {
        $checks = [];
        $add = function (string $key, string $label, string $status, string $detail, ?string $fix = null) use (&$checks): void {
            $checks[] = compact('key', 'label', 'status', 'detail', 'fix');
        };

        try {
            $t0 = hrtime(true);
            $pdo = $this->connect($this->c['database']);
            $ms = (int) round((hrtime(true) - $t0) / 1e6);
        } catch (PDOException $e) {
            $state = $e->getCode() === '3D000' || str_contains($e->getMessage(), 'does not exist') && str_contains($e->getMessage(), 'database') ? 'missing_database' : 'failed';
            $message = $this->clean($e->getMessage());
            if ($state === 'missing_database') {
                $can = $this->canCreate();
                $add('connect', 'Connection to the server', 'pass', "The server accepted the login, but the database \"{$this->c['database']}\" does not exist.");
                $add('database_exists', 'Database exists', 'fail', 'Database not found', $can ? 'Press "Create the database for me" (your user has the CREATEDB privilege), or create it yourself.' : "Create it yourself: createdb -E UTF8 -T template0 -O {$this->c['username']} {$this->c['database']}   (your user lacks CREATEDB).");

                return ['ok' => false, 'state' => 'missing_database', 'can_create' => $can, 'checks' => $checks, 'server_version' => null, 'error' => null];
            }
            $add('connect', 'Connection to the server', 'fail', $message, $this->hint($message));

            return ['ok' => false, 'state' => 'failed', 'can_create' => false, 'checks' => $checks, 'server_version' => null, 'error' => $message];
        }

        $add('connect', 'Connection to the server', 'pass', "Connected to {$this->c['host']}:{$this->c['port']} in {$ms} ms");

        // version
        $num = (int) $pdo->query('SHOW server_version_num')->fetchColumn();
        $major = intdiv($num, 10000);
        $ver = (string) $pdo->query('SHOW server_version')->fetchColumn();
        $min = (int) config('install.min_postgres');
        $rec = (int) config('install.recommended_postgres');
        $add('version', 'PostgreSQL version', $major >= $rec ? 'pass' : ($major >= $min ? 'warn' : 'fail'), "PostgreSQL {$ver}".($major >= $rec ? '' : ($major >= $min ? " (works; {$rec} or newer is recommended)" : " (need {$min} or newer)")), "Upgrade PostgreSQL to {$min} or newer (18 or 19 recommended).");

        // encoding
        $enc = (string) $pdo->query('SELECT pg_encoding_to_char(encoding) FROM pg_database WHERE datname = current_database()')->fetchColumn();
        $add('encoding', 'Database encoding', $enc === 'UTF8' ? 'pass' : 'fail', "Encoding is {$enc}", "The database must be UTF8 (Urdu and accented text). Create a new one: createdb -E UTF8 -T template0 {$this->c['database']}_utf8 and use that name here.");

        // privileges
        $createSchema = (bool) $pdo->query("SELECT has_schema_privilege(current_user, 'public', 'CREATE')")->fetchColumn();
        $add('privileges', 'Privileges (create tables)', $createSchema ? 'pass' : 'fail', $createSchema ? 'The user can create tables in schema public' : 'The user cannot create tables in schema public',
            "Run as an admin: GRANT ALL ON SCHEMA public TO {$this->c['username']}; (PostgreSQL 15+ no longer lets ordinary users create tables by default).");

        // emptiness
        $tables = (int) $pdo->query("SELECT count(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE'")->fetchColumn();
        $hasMigrations = (bool) $pdo->query("SELECT to_regclass('public.migrations') IS NOT NULL")->fetchColumn();
        if ($tables === 0) {
            $add('empty', 'Database is empty', 'pass', 'No tables yet (as expected)');
        } elseif ($hasMigrations) {
            $add('empty', 'Database is empty', 'warn', "Contains {$tables} tables from an earlier (possibly interrupted) installation. The installer will continue where it stopped and never drops anything.", 'Nothing to do unless you wanted a clean start; then create a new empty database.');
        } else {
            $add('empty', 'Database is empty', 'fail', "Contains {$tables} tables that do not belong to this application", 'Use a new, empty database so existing data is not mixed up with ours.');
        }

        // extensions
        $installed = array_column($pdo->query('SELECT extname FROM pg_extension')->fetchAll(PDO::FETCH_ASSOC), 'extname');
        $available = array_column($pdo->query('SELECT name FROM pg_available_extensions')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach ((array) config('install.pg_extensions') as $ext) {
            if (in_array($ext, $installed, true)) {
                $add('ext_'.$ext, "Extension {$ext}", 'pass', 'Already enabled');
            } elseif (in_array($ext, $available, true)) {
                $add('ext_'.$ext, "Extension {$ext}", 'pass', 'Available; the installer will enable it');
            } else {
                $add('ext_'.$ext, "Extension {$ext}", 'fail', 'Not available on this PostgreSQL server', 'Install the PostgreSQL "contrib" package (Debian/Ubuntu: sudo apt install postgresql-contrib or postgresql-NN-contrib) and retry.');
            }
        }

        $ok = ! collect($checks)->contains('status', 'fail');

        return ['ok' => $ok, 'state' => 'ready', 'can_create' => false, 'checks' => $checks, 'server_version' => $ver, 'error' => null];
    }

    /** Creates the database (UTF8, template0). Requires CREATEDB or superuser; the name is validated above and quoted. */
    public function create(): void
    {
        if (! $this->canCreate()) {
            throw new InvalidArgumentException('This database user is not allowed to create databases (CREATEDB privilege).');
        }
        $pdo = $this->connect($this->maintenanceDatabase());
        $name = '"'.$this->c['database'].'"';
        $pdo->exec("CREATE DATABASE {$name} ENCODING 'UTF8' TEMPLATE template0");
    }

    private function canCreate(): bool
    {
        try {
            $pdo = $this->connect($this->maintenanceDatabase());

            return (bool) $pdo->query('SELECT rolcreatedb OR rolsuper FROM pg_roles WHERE rolname = current_user')->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }

    private function maintenanceDatabase(): string
    {
        foreach (['postgres', 'template1'] as $db) {
            try {
                $this->connect($db);

                return $db;
            } catch (Throwable) {
            }
        }

        return 'postgres';
    }

    private function connect(string $database): PDO
    {
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;connect_timeout=%d', $this->c['host'], (int) $this->c['port'], $database, self::TIMEOUT);

        return new PDO($dsn, $this->c['username'], $this->c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => self::TIMEOUT, PDO::ATTR_EMULATE_PREPARES => false]);
    }

    /** Never echo the password back, whatever the driver put into its message. */
    private function clean(string $message): string
    {
        $message = str_replace($this->c['password'] !== '' ? $this->c['password'] : "\0", '••••', $message);
        $message = preg_replace('/^SQLSTATE\[[^\]]*\]:?\s*(\[\d+\])?\s*/', '', $message) ?? $message;

        return trim(mb_substr($message, 0, 300));
    }

    private function hint(string $message): string
    {
        return match (true) {
            str_contains($message, 'password authentication failed') => 'The user name or password is wrong. Check them (pg_hba.conf must allow password login from this machine).',
            str_contains($message, 'Connection refused'), str_contains($message, 'could not connect') => 'Nothing is listening at that host and port. Check the host/port and that PostgreSQL is running (sudo systemctl status postgresql). On Docker use the service name as host.',
            str_contains($message, 'timeout'), str_contains($message, 'timed out') => 'The server did not answer within 4 seconds. Check the host name, firewall and that PostgreSQL listens on that address (listen_addresses).',
            str_contains($message, 'could not translate host'), str_contains($message, 'Name or service not known') => 'The host name cannot be resolved. Check the spelling or use an IP address.',
            default => 'Check the host, port, user name and password and try again.',
        };
    }
}
