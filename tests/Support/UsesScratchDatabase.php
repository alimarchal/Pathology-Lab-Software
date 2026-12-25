<?php

namespace Tests\Support;

use App\Services\Ops\PgTools;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * For tests that need data COMMITTED in a database a second process (pg_dump) can see: they create their own migrated database, point the
 * default connection at it, and drop it again. The shared test database is never written to.
 */
trait UsesScratchDatabase
{
    /** @var list<string> */
    private array $scratchNames = [];

    private ?string $liveDatabase = null;

    protected function useScratchDatabase(string $suffix = 'src', bool $migrate = true): string
    {
        $name = $this->scratchName($suffix);
        $this->liveDatabase ??= (string) config('database.connections.'.config('database.default').'.database');
        PgTools::forDefault()->createDatabase($name);
        $this->scratchNames[] = $name;
        $this->switchDatabase($name);
        if ($migrate) {
            Artisan::call('migrate', ['--force' => true]);
        }

        return $name;
    }

    protected function scratchName(string $suffix): string
    {
        return 'ops_t_'.$suffix.'_'.Str::lower(Str::random(6));
    }

    protected function switchDatabase(string $name): void
    {
        $connection = config('database.default');
        config(["database.connections.{$connection}.database" => $name]);
        DB::purge($connection);
    }

    protected function dropScratchDatabases(): void
    {
        if ($this->liveDatabase === null) {
            return;
        }
        $this->switchDatabase($this->liveDatabase);
        $tools = PgTools::forDefault();
        foreach ($this->scratchNames as $n) {
            $tools->dropDatabase($n);
        }
        $this->scratchNames = [];
    }

    /** Extra databases created by the code under test (restore targets): dropped at the end too. */
    protected function trackDatabase(string $name): void
    {
        $this->scratchNames[] = $name;
    }
}
