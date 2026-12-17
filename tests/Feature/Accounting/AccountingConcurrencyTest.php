<?php

namespace Tests\Feature\Accounting;

use App\Services\Accounting\ChartSeeder;
use App\Services\Accounting\LedgerChainService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Real concurrency: several OS processes post journal entries for the same company at once. Voucher numbers must be unique and gapless,
 * the hash chain must stay one unbroken line. No RefreshDatabase (workers need committed rows); data is truncated in tearDown.
 */
class AccountingConcurrencyTest extends TestCase
{
    private ?array $lab = null;

    protected function tearDown(): void
    {
        if ($this->lab !== null) {
            DB::statement('TRUNCATE companies RESTART IDENTITY CASCADE');
            $this->lab = null;
        }

        parent::tearDown();
    }

    public function test_parallel_posters_get_gapless_voucher_numbers_and_an_unbroken_chain(): void
    {
        $this->lab = $this->createLab('Race Books');
        app(ChartSeeder::class)->seed($this->lab['company']->id);
        $startAt = microtime(true) + 1.5;

        $env = array_merge(getenv(), $_ENV, [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_HOST' => config('database.connections.pgsql.host'), 'DB_PORT' => (string) config('database.connections.pgsql.port'),
            'DB_DATABASE' => config('database.connections.pgsql.database'), 'DB_USERNAME' => config('database.connections.pgsql.username'),
            'DB_PASSWORD' => config('database.connections.pgsql.password'), 'DB_URL' => '',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ]);

        $procs = [];
        foreach (range(0, 3) as $i) {
            $cmd = [PHP_BINARY, base_path('tests/Support/accounting_worker.php'), (string) $this->lab['company']->id, (string) $this->lab['branch']->id, '10', sprintf('%.6F', $startAt)];
            $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            $this->assertIsResource($process);
            $procs[$i] = [$process, $pipes];
        }

        $vouchers = [];
        foreach ($procs as $i => [$process, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "worker {$i} crashed:\n{$err}\n{$out}");
            $result = json_decode(trim(strrchr("\n".trim($out), "\n")), true);
            $this->assertIsArray($result, "worker {$i}: {$out} {$err}");
            $this->assertSame(0, $result['failed'], 'worker errors: '.json_encode($result['errors']));
            $vouchers = array_merge($vouchers, $result['vouchers']);
        }

        $this->assertCount(40, $vouchers);
        $this->assertCount(40, array_unique($vouchers), 'duplicate voucher number');
        $numeric = array_map(fn ($v) => (int) substr($v, strrpos($v, '-') + 1), $vouchers);
        sort($numeric);
        $this->assertSame(range(1, 40), $numeric, 'voucher numbers must be 1..40 without gaps');

        $seqs = DB::table('accounting_journal_entries')->where('company_id', $this->lab['company']->id)->orderBy('chain_seq')->pluck('chain_seq')->map(fn ($s) => (int) $s)->all();
        $this->assertSame(range(1, 40), $seqs);
        $this->assertSame([], app(LedgerChainService::class)->verify($this->lab['company']->id)['problems']);
    }
}
