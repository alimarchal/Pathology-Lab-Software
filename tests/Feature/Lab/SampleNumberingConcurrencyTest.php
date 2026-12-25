<?php

namespace Tests\Feature\Lab;

use App\Models\Branch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** OS processes race for tube numbers of one lab (two branches, one shared counter): no duplicates, no gaps, rolled-back draws are reused. */
class SampleNumberingConcurrencyTest extends TestCase
{
    use BuildsLabFixtures;

    private ?array $lab = null;

    protected function tearDown(): void
    {
        if ($this->lab !== null) {
            $this->wipeCommittedData();
            $this->lab = null;
        }

        parent::tearDown();
    }

    public function test_parallel_numbering_is_unique_and_gapless_even_with_rollbacks(): void
    {
        $this->lab = $this->bootLab('Race Tubes');
        $cid = $this->lab['company']->id;
        $branches = [$this->lab['branch']->id, $this->asSystem(fn () => Branch::factory()->create(['company_id' => $cid, 'code' => 'EAST']))->id];
        // no {BRANCH}: both branches draw from ONE company counter
        $this->asSystem(fn () => DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'company_id' => $cid, 'branch_id' => null, 'group' => 'samples', 'key' => 'samples.numbering',
            'value' => json_encode(['mode' => 'auto', 'format' => '{YY}{MM}{DD}-{SEQ:4}', 'reset' => 'daily', 'start' => 1, 'use_type_prefix' => false, 'type_prefixes' => []]), 'created_at' => now(), 'updated_at' => now()]));
        $startAt = microtime(true) + 2.0;

        $env = array_merge(getenv(), $_ENV, [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => config('database.default'), 'DB_HOST' => config('database.connections.'.config('database.default').'.host'), 'DB_PORT' => (string) config('database.connections.'.config('database.default').'.port'),
            'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'), 'DB_USERNAME' => config('database.connections.'.config('database.default').'.username'),
            'DB_PASSWORD' => config('database.connections.'.config('database.default').'.password'), 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ]);

        $procs = [];
        foreach ([0, 1, 0, 1] as $i => $b) {
            $cmd = [PHP_BINARY, base_path('tests/Support/sample_number_worker.php'), (string) $cid, $branches[$b], '10', '4', sprintf('%.6F', $startAt)];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            $this->assertIsResource($p, "worker {$i} failed to start");
            $procs[$i] = [$p, $pipes];
        }

        $issued = [];
        $rolled = 0;
        foreach ($procs as $i => [$p, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($p), "worker {$i} crashed:\n{$err}\n{$out}");
            $d = json_decode(trim(strrchr("\n".trim($out), "\n")), true);
            $this->assertIsArray($d, "worker {$i}: no result\n{$out}\n{$err}");
            $issued = array_merge($issued, $d['issued']);
            $rolled += $d['rolled_back'];
        }

        $this->assertGreaterThan(0, $rolled);
        $this->assertSame(count($issued), count(array_unique($issued)), 'a tube number was issued twice');
        $seq = collect($issued)->map(fn ($n) => (int) substr($n, -4))->sort()->values()->all();
        $this->assertSame(range(1, count($issued)), $seq, 'numbers must be gapless: a rolled-back draw is handed out again');
    }
}
