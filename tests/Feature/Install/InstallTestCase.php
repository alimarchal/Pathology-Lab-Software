<?php

namespace Tests\Feature\Install;

use App\Support\Install\EnvWriter;
use App\Support\Install\InstallState;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

/**
 * Base for the installer tests. APP_ENV=testing normally behaves as "installed", so these tests switch the real logic on
 * (install.enforce_in_testing), send every installer file (.env, lock, key, state, public link) to a scratch folder and, when
 * a real database is needed, create and drop their own scratch database. Nothing here touches the working .env or storage/.
 */
abstract class InstallTestCase extends TestCase
{
    protected string $dir;

    /** @var array<string, mixed> */
    private array $originalDb = [];

    private ?string $scratchDb = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/labinst-'.bin2hex(random_bytes(5));
        mkdir($this->dir.'/storage/app/public', 0775, true);
        copy(base_path('.env.example'), $this->dir.'/.env.example');
        copy(base_path('.env.example'), $this->dir.'/.env');

        $this->originalDb = config('database.connections.pgsql');
        config([
            'install.enforce_in_testing' => true,
            'install.open' => false,
            'install.paths' => [
                'lock' => $this->dir.'/storage/app/installed.json',
                'key' => $this->dir.'/storage/app/install-key.txt',
                'state' => $this->dir.'/storage/app/installer-state.json',
                'env' => $this->dir.'/.env',
                'env_example' => $this->dir.'/.env.example',
                'public_link' => $this->dir.'/public-storage',
                'storage_public' => $this->dir.'/storage/app/public',
            ],
            // a database that does not exist: nothing may be "adopted" from the shared test database
            'database.connections.pgsql.database' => 'inst_t_nothing_here',
        ]);
        // the installer reads the database from .env on every request: point the scratch .env at a database that does not exist
        (new EnvWriter($this->dir.'/.env'))->set(['DB_CONNECTION' => config('database.default'), 'DB_HOST' => $this->originalDb['host'], 'DB_PORT' => (int) $this->originalDb['port'], 'DB_DATABASE' => 'inst_t_nothing_here', 'DB_USERNAME' => $this->originalDb['username'], 'DB_PASSWORD' => (string) $this->originalDb['password']]);
        DB::purge('pgsql');
        InstallState::flush();
    }

    protected function tearDown(): void
    {
        config(['install.enforce_in_testing' => false, 'database.connections.pgsql' => $this->originalDb]);
        DB::purge('pgsql');
        InstallState::flush();
        if ($this->scratchDb !== null) {
            $this->admin()->exec('DROP DATABASE IF EXISTS "'.$this->scratchDb.'" WITH (FORCE)');
        }
        $this->rrmdir($this->dir);
        parent::tearDown();
    }

    /** Creates an empty UTF8 database for this test and returns its connection details. @return array{host: string, port: int, database: string, username: string, password: string} */
    protected function scratchDatabase(): array
    {
        $this->scratchDb = 'inst_t_'.bin2hex(random_bytes(4));
        $this->admin()->exec('CREATE DATABASE "'.$this->scratchDb.'" ENCODING \'UTF8\' TEMPLATE template0');

        return $this->details($this->scratchDb);
    }

    /** @return array{host: string, port: int, database: string, username: string, password: string} */
    protected function details(string $database): array
    {
        return ['host' => $this->originalDb['host'], 'port' => (int) $this->originalDb['port'], 'database' => $database, 'username' => $this->originalDb['username'], 'password' => (string) $this->originalDb['password']];
    }

    protected function scratchName(): string
    {
        $this->scratchDb = 'inst_t_'.bin2hex(random_bytes(4));

        return $this->scratchDb;
    }

    private function admin(): PDO
    {
        $c = $this->originalDb;

        return new PDO(sprintf('pgsql:host=%s;port=%s;dbname=postgres', $c['host'], $c['port']), $c['username'], (string) $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    protected function unlocked(): static
    {
        return $this->withSession(['installer_unlocked' => true]);
    }

    private function rrmdir(string $d): void
    {
        if (! is_dir($d)) {
            return;
        }
        foreach (scandir($d) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $d.'/'.$f;
            is_dir($p) && ! is_link($p) ? $this->rrmdir($p) : @unlink($p);
        }
        @rmdir($d);
    }
}
