<?php

namespace Tests\Feature\Services;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Real concurrency: several OS processes, each with its own PostgreSQL connection, race for the same sequence.
 * This deliberately does NOT use RefreshDatabase (its wrapping transaction would hide the data from the workers);
 * the committed rows are removed in tearDown. A fresh company is used so the sequence row does not exist yet and the
 * "first use" insert race is exercised too.
 */
class ConcurrentNumberSequenceTest extends TestCase
{
    private ?array $lab = null;

    protected function tearDown(): void
    {
        if ($this->lab !== null) {
            $this->wipeCommittedData();
            $this->lab = null;
        }

        parent::tearDown();
    }

    /**
     * @param  list<array{count:int, hold_ms:int, rollback_every:int}>  $workers
     * @return list<array{issued: list<string>, rolled_back: int}>
     */
    private function race(string $type, array $workers): array
    {
        $this->lab = $this->createLab('Race Lab');
        $startAt = microtime(true) + 1.5; // give every PHP process time to boot before the gun fires

        $env = array_merge(getenv(), $_ENV, [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => config('database.default'), 'DB_HOST' => config('database.connections.'.config('database.default').'.host'), 'DB_PORT' => (string) config('database.connections.'.config('database.default').'.port'),
            'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'), 'DB_USERNAME' => config('database.connections.'.config('database.default').'.username'),
            'DB_PASSWORD' => config('database.connections.'.config('database.default').'.password'), 'DB_URL' => '',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ]);

        $procs = [];
        foreach ($workers as $i => $w) {
            $cmd = [PHP_BINARY, base_path('tests/Support/sequence_worker.php'),
                (string) $this->lab['company']->id, (string) $this->lab['branch']->id, $type,
                (string) $w['count'], (string) $w['hold_ms'], (string) $w['rollback_every'], sprintf('%.6F', $startAt)];
            $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            $this->assertIsResource($process, "worker {$i} failed to start");
            $procs[$i] = [$process, $pipes];
        }

        $results = [];
        foreach ($procs as $i => [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);

            $this->assertSame(0, $exit, "worker {$i} crashed:\n{$stderr}\n{$stdout}");
            $decoded = json_decode(trim(strrchr("\n".trim($stdout), "\n")), true);
            $this->assertIsArray($decoded, "worker {$i} printed no result:\n{$stdout}\n{$stderr}");
            $results[$i] = $decoded;
        }

        return $results;
    }

    private function numeric(string $number): int
    {
        preg_match('/(\d+)$/', $number, $m);

        return (int) $m[1];
    }

    public function test_four_processes_racing_get_unique_gapless_numbers(): void
    {
        $results = $this->race('order', array_fill(0, 4, ['count' => 25, 'hold_ms' => 0, 'rollback_every' => 0]));

        $all = array_merge(...array_column($results, 'issued'));
        $this->assertCount(100, $all, 'every call must return a number');
        $this->assertCount(100, array_unique($all), 'duplicate document number issued under concurrency');

        $numeric = array_map($this->numeric(...), $all);
        sort($numeric);
        $this->assertSame(range(1, 100), $numeric, 'numbers must be exactly 1..100 with no gap');

        $this->assertSame(101, (int) DB::table('number_sequences')->where('company_id', $this->lab['company']->id)->where('type', 'order')->value('next_value'));
        $this->assertSame(1, DB::table('number_sequences')->where('company_id', $this->lab['company']->id)->where('type', 'order')->count(), 'racing first-use must create exactly one counter row');
    }

    public function test_row_lock_serialises_workers_that_hold_the_transaction_open(): void
    {
        $started = microtime(true);
        $results = $this->race('invoice', array_fill(0, 3, ['count' => 5, 'hold_ms' => 40, 'rollback_every' => 0]));

        $all = array_merge(...array_column($results, 'issued'));
        $this->assertCount(15, array_unique($all));

        $numeric = array_map($this->numeric(...), $all);
        sort($numeric);
        $this->assertSame(range(1, 15), $numeric);

        // 15 draws x 40ms held under one row lock cannot overlap: proves the callers really queued on the lock.
        $this->assertGreaterThan(0.55, microtime(true) - $started - 1.5);
    }

    public function test_rollbacks_in_one_process_never_burn_numbers_for_the_others(): void
    {
        $results = $this->race('receipt', [
            ['count' => 12, 'hold_ms' => 5, 'rollback_every' => 3],
            ['count' => 12, 'hold_ms' => 5, 'rollback_every' => 4],
            ['count' => 12, 'hold_ms' => 0, 'rollback_every' => 0],
        ]);

        $rolledBack = array_sum(array_column($results, 'rolled_back'));
        $this->assertSame(4 + 3, $rolledBack);

        $all = array_merge(...array_column($results, 'issued'));
        $committed = 36 - $rolledBack;
        $this->assertCount($committed, $all);
        $this->assertCount($committed, array_unique($all));

        $numeric = array_map($this->numeric(...), $all);
        sort($numeric);
        $this->assertSame(range(1, $committed), $numeric, 'rolled-back draws must not leave gaps in committed numbers');
        $this->assertSame($committed + 1, (int) DB::table('number_sequences')->where('company_id', $this->lab['company']->id)->where('type', 'receipt')->value('next_value'));
    }
}
