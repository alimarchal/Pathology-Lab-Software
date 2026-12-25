<?php

namespace Tests\Feature\Performance;

use App\Services\Lab\OrderService;
use App\Services\NumberSequenceService;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/**
 * Real concurrency, real PostgreSQL, one OS process (= one connection) per simulated request. Not wrapped in a transaction (the workers must see
 * committed rows); tearDown truncates the scratch database exactly like the other concurrency suites, so run it on a scratch database only.
 *
 * Scenarios: 20 parallel numbers, double payment submit, concurrent approve, opposite lock order (deadlock), parallel dashboard refresh
 * (advisory lock), a long transaction that must not block other writers.
 */
class ConcurrencyScenariosTest extends TestCase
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

    /** @return array<string, string> */
    private function env(): array
    {
        return array_merge(getenv(), $_ENV, [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => config('database.default'), 'DB_HOST' => config('database.connections.'.config('database.default').'.host'), 'DB_PORT' => (string) config('database.connections.'.config('database.default').'.port'),
            'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'), 'DB_USERNAME' => config('database.connections.'.config('database.default').'.username'),
            'DB_PASSWORD' => config('database.connections.'.config('database.default').'.password'), 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ]);
    }

    /**
     * Start one worker per entry of $perWorker (each entry = the scenario arguments of that worker) behind a common start barrier.
     *
     * @param  list<array{user: string, args: list<string|int>}>  $perWorker
     * @return list<array{ok: int, errors: list<string>, ms: list<float>}>
     */
    private function race(string $scenario, array $perWorker, float $boot = 2.5): array
    {
        $startAt = microtime(true) + $boot; // 20 PHP processes need a moment to boot before the gun fires
        $procs = [];
        foreach ($perWorker as $i => $w) {
            $cmd = [PHP_BINARY, base_path('tests/Support/perf_worker.php'), $scenario, (string) $this->lab['company']->id, (string) $this->lab['branch']->id, $w['user'], sprintf('%.6F', $startAt), ...array_map('strval', $w['args'])];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $this->env());
            $this->assertIsResource($p, "worker {$i} failed to start");
            $procs[$i] = [$p, $pipes];
        }

        $results = [];
        foreach ($procs as $i => [$p, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($p), "worker {$i} crashed:\n{$stderr}\n{$stdout}");
            $decoded = json_decode(trim(strrchr("\n".trim($stdout), "\n")), true);
            $this->assertIsArray($decoded, "worker {$i} printed no result:\n{$stdout}\n{$stderr}");
            $results[$i] = $decoded;
        }

        return $results;
    }

    /** One real order with its invoice ('issued', balance = total) created through the application service. */
    private function orderWithInvoice(): array
    {
        $lab = $this->lab;
        $patient = $this->patient($lab);
        $r = $this->inLab($lab, fn () => app(OrderService::class)->create(['patient_id' => $patient->id, 'collect_now' => true, 'items' => [['type' => 'test', 'id' => $lab['hb']->id]]], $lab['reception']));
        $invoice = DB::table('invoices')->where('order_id', $r['order']['id'])->first();

        return [$r['order']['id'], $invoice];
    }

    private function realErrors(array $results): array
    {
        return array_values(array_filter(array_merge(...array_column($results, 'errors')), fn ($e) => ! str_starts_with($e, 'rule:')));
    }

    public function test_twenty_parallel_requests_get_unique_gapless_numbers(): void
    {
        $this->lab = $this->bootLab('Twenty Lab');
        $startAt = microtime(true) + 3.0;
        $procs = [];
        for ($i = 0; $i < 20; $i++) {
            $cmd = [PHP_BINARY, base_path('tests/Support/sequence_worker.php'), (string) $this->lab['company']->id, (string) $this->lab['branch']->id, 'invoice', '10', '0', '0', sprintf('%.6F', $startAt)];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $this->env());
            $this->assertIsResource($p);
            $procs[] = [$p, $pipes];
        }

        $numbers = [];
        foreach ($procs as $i => [$p, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($p), "worker {$i}: {$stderr}");
            $d = json_decode(trim(strrchr("\n".trim($stdout), "\n")), true);
            $this->assertIsArray($d, $stdout.$stderr);
            $numbers = array_merge($numbers, $d['issued']);
        }

        $this->assertCount(200, $numbers);
        $this->assertCount(200, array_unique($numbers), 'a number was issued twice');
        $nums = collect($numbers)->map(fn ($n) => (int) preg_replace('/\D+/', '', substr($n, -6)))->sort()->values()->all();
        $this->assertSame(range(1, 200), $nums, 'numbers must be gapless under 20 parallel callers');
        $this->assertSame(201, (int) DB::table('number_sequences')->where('type', 'invoice')->value('next_value'));
    }

    public function test_double_submit_of_a_payment_records_exactly_one_payment(): void
    {
        $this->lab = $this->bootLab('Double Pay Lab');
        [, $invoice] = $this->orderWithInvoice();
        $cents = (int) round(((float) $invoice->subtotal - (float) $invoice->discount_total + (float) $invoice->tax_total) * 100);
        $this->assertGreaterThan(0, $cents);

        $users = [$this->lab['reception'], $this->staff($this->lab, 'Receptionist'), $this->staff($this->lab, 'Receptionist')];
        $workers = [];
        for ($i = 0; $i < 6; $i++) { // a double-clicking cashier, a retrying client and a second terminal
            $workers[] = ['user' => $users[$i % 3]->id, 'args' => [$invoice->id, $cents]];
        }
        $results = $this->race('pay', $workers);

        $this->assertSame([], $this->realErrors($results), 'only business-rule refusals are acceptable');
        $this->assertSame(1, array_sum(array_column($results, 'ok')), 'exactly one submit wins');
        $this->assertSame(1, DB::table('payments')->where('invoice_id', $invoice->id)->count());
        $row = DB::table('invoices')->where('id', $invoice->id)->first();
        $this->assertSame('paid', $row->status);
        $this->assertEqualsWithDelta($cents / 100, (float) $row->amount_paid, 0.001, 'paid exactly once');
        $this->assertSame(1, (int) DB::table('number_sequences')->where('type', 'receipt')->value('next_value') - 1, 'the losers must not burn receipt numbers');
    }

    public function test_concurrent_approve_signs_off_once(): void
    {
        $this->lab = $this->bootLab('Approve Lab');
        $co = $this->lab['company']->id;
        [$orderId] = $this->orderWithInvoice();
        $entered = $this->lab['owner']->id;
        $item = DB::table('order_items')->where('order_id', $orderId)->first();
        $param = DB::table('test_parameters')->where('test_id', $item->test_id)->value('id');
        $this->asSystem(function () use ($co, $item, $param, $entered) {
            DB::table('results')->where('order_item_id', $item->id)->delete();
            $this->ins('results', ['company_id' => $co, 'order_item_id' => $item->id, 'parameter_id' => $param, 'value_numeric' => 14.2, 'flag' => 'normal', 'status' => 'verified',
                'entered_by' => $entered, 'entered_at' => now()->subHour(), 'verified_by' => $entered, 'verified_at' => now()->subMinutes(30)]);
            DB::table('order_items')->where('id', $item->id)->update(['status' => 'verified']);
        });

        $pathologists = [$this->staff($this->lab, 'Pathologist'), $this->staff($this->lab, 'Pathologist'), $this->staff($this->lab, 'Pathologist')];
        $workers = [];
        for ($i = 0; $i < 6; $i++) {
            $workers[] = ['user' => $pathologists[$i % 3]->id, 'args' => [$orderId]];
        }
        $results = $this->race('approve', $workers);

        $this->assertSame([], $this->realErrors($results));
        // approve() on lines that are already approved is a quiet no-op (not an error), so what must hold is the end state: signed off once, audited once
        $this->assertSame(1, DB::table('results')->where('order_item_id', $item->id)->where('status', 'approved')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('company_id', $co)->whereRaw("new_values->>'action' = 'results_approved'")->whereRaw("(new_values->>'count')::int > 0")->count(), 'exactly one audit entry records an actual approval: '.json_encode(DB::table('audit_logs')->where('company_id', $co)->whereRaw("new_values->>'action' = 'results_approved'")->pluck('new_values')));
    }

    public function test_opposite_lock_order_on_two_stock_batches_never_deadlocks(): void
    {
        $this->lab = $this->bootLab('Stock Lab');
        $co = $this->lab['company']->id;
        $br = $this->lab['branch']->id;
        $item = $this->ins('items', ['company_id' => $co, 'sku' => 'RG-1', 'name' => 'Reagent']);
        $mk = fn (string $no) => $this->ins('stock_batches', ['company_id' => $co, 'branch_id' => $br, 'item_id' => $item, 'batch_no' => $no, 'quantity_received' => 1000, 'quantity_on_hand' => 1000, 'unit_cost' => 1]);
        [$a, $b] = [$mk('A'), $mk('B')];
        $this->assertNotSame($a, $b);

        $u = $this->lab['owner']->id;
        $workers = [];
        for ($i = 0; $i < 6; $i++) {
            $workers[] = ['user' => $u, 'args' => $i % 2 === 0 ? [$a, $b, 12] : [$b, $a, 12]];
        }
        $results = $this->race('stock', $workers);

        $errors = $this->realErrors($results);
        $deadlocks = array_values(array_filter($errors, fn ($e) => str_contains($e, '40P01') || stripos($e, 'deadlock') !== false));
        $this->assertSame([], $deadlocks, 'opposite lock order deadlocked (PostgreSQL aborted a victim): '.implode(' | ', $deadlocks));
        $this->assertSame([], $errors);
        $this->assertSame(72, array_sum(array_column($results, 'ok')));
        $this->assertSame(1000 - 72, (int) DB::table('stock_batches')->where('id', $a)->value('quantity_on_hand'));
        $this->assertSame(1000 - 72, (int) DB::table('stock_batches')->where('id', $b)->value('quantity_on_hand'));
        $this->assertSame(144, DB::table('stock_movements')->where('company_id', $co)->count(), 'every issue left exactly one append-only movement');
    }

    public function test_parallel_dashboard_refreshes_do_not_collide(): void
    {
        $this->lab = $this->bootLab('Stats Race Lab');
        $this->orderWithInvoice(); // today has data, so every worker has rows to delete and insert
        $workers = array_fill(0, 6, ['user' => $this->lab['owner']->id, 'args' => [1]]);
        $results = $this->race('stats', $workers);

        $this->assertSame([], $this->realErrors($results), 'the refresh of one company is serialised by an advisory lock; no unique violation');
        $this->assertSame(6, array_sum(array_column($results, 'ok')));
        $this->assertSame(1, (int) DB::table('daily_branch_stats')->where('company_id', $this->lab['company']->id)->whereDate('stat_date', '>=', now()->subDays(2))->count(), 'one row per branch and day');
    }

    public function test_a_long_transaction_does_not_block_writers_and_health_check_reports_it(): void
    {
        $this->lab = $this->bootLab('Long Tx Lab');
        $holder = proc_open([PHP_BINARY, base_path('tests/Support/perf_worker.php'), 'hold', (string) $this->lab['company']->id, (string) $this->lab['branch']->id, (string) $this->lab['owner']->id, sprintf('%.6F', microtime(true) + 1.0), '5'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $this->env());
        $this->assertIsResource($holder);
        usleep(3_500_000); // the holder is now inside its transaction

        // writers are not blocked by a transaction that touches no shared rows
        $t = microtime(true);
        DB::transaction(fn () => app(NumberSequenceService::class)->next('invoice', $this->lab['branch'], null, $this->lab['company']->id));
        $this->assertLessThan(1.0, microtime(true) - $t, 'a writer waited on an unrelated long transaction');

        config(['perf.health.long_transaction_seconds' => 1]);
        $this->artisan('lab:db:health', ['--json' => true])->expectsOutputToContain('long transactions')->assertExitCode(1);

        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($holder);
    }
}
