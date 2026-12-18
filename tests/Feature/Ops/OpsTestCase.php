<?php

namespace Tests\Feature\Ops;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

abstract class OpsTestCase extends TestCase
{
    use RefreshDatabase;

    protected string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.testing.ensure_pages_exist' => false, 'backup.pbkdf2_iterations' => 1000]);
        $this->tmp = sys_get_temp_dir().'/ops-'.bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->rmrf($this->tmp);
        parent::tearDown();
    }

    protected function rmrf(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                is_dir("$dir/$f") ? $this->rmrf("$dir/$f") : @unlink("$dir/$f");
            }
        }
        @rmdir($dir);
    }

    protected function signIn(User $user): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        return $this->actingAs($user, 'web');
    }

    /** A stand-in pg_dump: records its arguments and environment, writes a recognisable "dump" to --file=. */
    protected function fakePgDump(string $mode = 'ok'): string
    {
        $script = $this->tmp.'/fake_pg_dump.sh';
        $body = $mode === 'ok'
            ? 'for a in "$@"; do case "$a" in --file=*) printf "FAKE-PG-DUMP" > "${a#--file=}";; esac; done; exit 0'
            : 'echo "pg_dump: error: connection to server failed" >&2; exit 1';
        file_put_contents($script, "#!/bin/sh\necho \"\$@\" > {$this->tmp}/argv.txt\nenv > {$this->tmp}/env.txt\n{$body}\n");
        chmod($script, 0755);

        return $script;
    }
}
