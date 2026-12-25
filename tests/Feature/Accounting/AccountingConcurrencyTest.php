<?php

namespace Tests\Feature\Accounting;

use App\Models\Accounting\AccountingPeriod;
use App\Services\Accounting\ChartSeeder;
use App\Services\Accounting\JournalService;
use App\Services\Accounting\LedgerChainService;
use App\Services\Accounting\PeriodService;
use App\Services\Lab\OrderService;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/**
 * Real concurrency: several OS processes post journal entries for the same company at once. Voucher numbers must be unique and gapless,
 * the hash chain must stay one unbroken line. No RefreshDatabase (workers need committed rows); data is truncated in tearDown.
 */
class AccountingConcurrencyTest extends TestCase
{
    use BuildsAccountingWorld, BuildsLabFixtures;

    private ?array $lab = null;

    protected function tearDown(): void
    {
        if ($this->lab !== null) {
            $this->wipeCommittedData();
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
            'APP_ENV' => 'testing', 'DB_CONNECTION' => config('database.default'), 'DB_HOST' => config('database.connections.'.config('database.default').'.host'), 'DB_PORT' => (string) config('database.connections.'.config('database.default').'.port'),
            'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'), 'DB_USERNAME' => config('database.connections.'.config('database.default').'.username'),
            'DB_PASSWORD' => config('database.connections.'.config('database.default').'.password'), 'DB_URL' => '',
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

    /** Two tills write bills with a payment (invoice, then receipt, in one transaction) while two others take payments on older invoices. */
    public function test_bills_and_payments_at_the_same_time_never_deadlock(): void
    {
        $this->lab = $this->bootAccounting('Race Tills');
        $patient = $this->patient($this->lab);
        $old = [];
        foreach (range(1, 20) as $i) {
            $r = $this->inLab($this->lab, fn () => app(OrderService::class)->create(['patient_id' => $patient->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id]]], $this->lab['reception']));
            $old[] = $r['invoice']['id'];
        }
        $user = $this->lab['reception']->id;

        $errors = $this->race([
            ['bill', $user, [$patient->id, $this->lab['hb']->id, 10]], ['bill', $user, [$patient->id, $this->lab['glu']->id, 10]],
            ['collect', $user, array_slice($old, 0, 10)], ['collect', $user, array_slice($old, 10)],
        ]);

        $this->assertSame([], $errors);
        $this->assertSame(40, DB::table('payments')->where('company_id', $this->lab['company']->id)->count());
        $this->assertSame([], app(LedgerChainService::class)->verify($this->lab['company']->id)['problems']);
    }

    /** One worker issues two batches in one transaction, the others issue one of them: the movement of the first batch is posted before the second is locked. */
    public function test_stock_issues_of_shared_batches_never_deadlock(): void
    {
        $this->lab = $this->bootAccounting('Race Store');
        $batches = $this->asSystem(function () {
            $cid = $this->lab['company']->id;

            return collect(['RGA', 'RGB'])->map(fn (string $sku) => $this->ins('stock_batches', [
                'company_id' => $cid, 'branch_id' => $this->lab['branch']->id, 'item_id' => $this->ins('items', ['company_id' => $cid, 'sku' => $sku, 'name' => $sku, 'category' => 'reagent', 'uom' => 'box']),
                'batch_no' => 'B1', 'quantity_received' => 500, 'quantity_on_hand' => 500, 'unit_cost' => 10, 'received_at' => now(),
            ]))->sort()->values()->all();
        });
        $user = $this->lab['store']->id;

        $errors = $this->race([['stock', $user, [$batches[0], $batches[1], 15]], ['issue', $user, [$batches[1], 25]], ['issue', $user, [$batches[1], 25]]]);

        $this->assertSame([], $errors);
        $this->assertSame([], app(LedgerChainService::class)->verify($this->lab['company']->id)['problems']);
    }

    /** A posting and a close of the same period at once: the close waits for the posting, or the posting is refused. No entry lands in a closed period. */
    public function test_a_period_closes_after_the_postings_that_started_before_it(): void
    {
        $this->lab = $this->bootAccounting('Race Close');
        $entry = ['branch_id' => $this->lab['branch']->id, 'entry_date' => now()->toDateString(), 'description' => 'race', 'voucher_type' => 'JV'];
        $lines = [['account_id' => $this->role($this->lab, 'cash', $this->lab['branch']->id), 'debit' => 10], ['account_id' => $this->role($this->lab, 'capital'), 'credit' => 10]];
        $journal = app(JournalService::class);
        $draft = $this->inLab($this->lab, fn () => $journal->draft($entry, $lines));
        $period = $draft->accounting_period_id;
        $status = fn () => DB::table('accounting_periods')->where('id', $period)->value('status');
        $close = ['close', $this->lab['owner']->id, [$period]];

        $patient = $this->patient($this->lab);

        // an existing draft is being posted: the close still counts it as a draft
        DB::beginTransaction();
        $this->inLab($this->lab, fn () => $journal->post($draft));
        $this->assertSame(['rule:period_has_drafts'], $this->race([$close], 1.0));
        DB::commit();

        // a new entry is being posted: the close waits for it
        DB::beginTransaction();
        $this->inLab($this->lab, fn () => $journal->record($entry, $lines));
        $started = $this->start([$close], 1.0);
        sleep(4);
        $this->assertTrue(proc_get_status($started[0][0])['running'], 'the close must wait for the open posting');
        DB::commit();
        $this->assertSame([], $this->finish($started));
        $this->assertSame('closed', $status());

        // the period is being closed: the posting waits and is refused
        DB::table('accounting_periods')->where('id', $period)->update(['status' => 'open', 'closed_at' => null, 'closed_by' => null]);
        DB::beginTransaction();
        $this->inLab($this->lab, fn () => app(PeriodService::class)->close(AccountingPeriod::query()->findOrFail($period), $this->lab['owner']));
        $started = $this->start([['bill', $this->lab['reception']->id, [$patient->id, $this->lab['hb']->id, 1]]], 1.0);
        sleep(4);
        DB::commit();
        $this->assertSame(['rule:period_closed'], $this->finish($started));
        $this->assertSame(2, DB::table('accounting_journal_entries')->where('accounting_period_id', $period)->count());
    }

    /**
     * Run perf_worker.php scenarios at the same time, one OS process each.
     *
     * @param  list<array{0: string, 1: string, 2: list<string|int>}>  $workers  scenario, user id, arguments
     * @return list<string> every error of every worker
     */
    private function race(array $workers, float $boot = 3.0): array
    {
        return $this->finish($this->start($workers, $boot));
    }

    /**
     * @param  list<array{0: string, 1: string, 2: list<string|int>}>  $workers
     * @return list<array{0: resource, 1: array<int, resource>}>
     */
    private function start(array $workers, float $boot): array
    {
        $startAt = microtime(true) + $boot;
        $env = array_merge(getenv(), $_ENV, [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => config('database.default'), 'DB_HOST' => config('database.connections.'.config('database.default').'.host'), 'DB_PORT' => (string) config('database.connections.'.config('database.default').'.port'),
            'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'), 'DB_USERNAME' => config('database.connections.'.config('database.default').'.username'),
            'DB_PASSWORD' => config('database.connections.'.config('database.default').'.password'), 'DB_URL' => '',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ]);

        $procs = [];
        foreach ($workers as [$scenario, $userId, $args]) {
            $cmd = [PHP_BINARY, base_path('tests/Support/perf_worker.php'), $scenario, (string) $this->lab['company']->id, (string) $this->lab['branch']->id, $userId, sprintf('%.6F', $startAt), ...array_map('strval', $args)];
            $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            $this->assertIsResource($process);
            $procs[] = [$process, $pipes];
        }

        return $procs;
    }

    /**
     * @param  list<array{0: resource, 1: array<int, resource>}>  $procs
     * @return list<string>
     */
    private function finish(array $procs): array
    {
        $errors = [];
        foreach ($procs as $i => [$process, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            $this->assertSame(0, proc_close($process), "worker {$i} crashed:\n{$err}\n{$out}");
            $errors = [...$errors, ...json_decode(trim(strrchr("\n".trim($out), "\n")), true)['errors']];
        }

        return $errors;
    }
}
