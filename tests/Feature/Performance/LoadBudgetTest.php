<?php

namespace Tests\Feature\Performance;

use App\Models\Party\Patient;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\CountsQueries;
use Tests\TestCase;

/**
 * Latency + query-count budgets for the hot paths against production-sized data (php artisan lab:load-seed on a SCRATCH database).
 *
 *   LAB_LOAD=1 vendor/bin/phpunit -c <phpunit.xml pointing at the loaded db> --filter LoadBudgetTest
 *   LAB_PERF_EXPLAIN=1  also writes EXPLAIN (ANALYZE, BUFFERS) of every query slower than 2 ms to storage/perf/explain/<path>.txt
 *   LAB_PERF_REPORT=/path/report.md  writes the p50/p95/queries table
 *   LAB_PERF_RUNS=5 / LAB_PERF_SOFT=1  fewer requests per path, record without asserting (baseline of a slow system)
 *   LAB_PERF_SKIP=test_a,test_b        skip tests by method name (a baseline request that takes minutes)
 *
 * Skipped (and says so) unless LAB_LOAD=1 and the load companies exist. No RefreshDatabase: it only READS the loaded data
 * (patient search leaves audit rows, the same as in production). Each request goes through the real middleware stack, so the numbers include
 * framework overhead; they are measured in-process on one connection (a floor for what a browser sees, not a network benchmark).
 */
class LoadBudgetTest extends TestCase
{
    use CountsQueries;

    /** requests per measured path (LAB_PERF_RUNS, default 20; use 5 on a baseline where a request takes seconds) */
    private int $runs = 20;

    /** @var array<string, array{p50: float, p95: float, max: float, queries: int, budget: int, rows: int}> */
    private static array $report = [];

    private string $companyId;

    private string $branchId;

    private User $owner;

    /** @var list<Patient> */
    private array $patients;

    /** @var list<object> */
    private array $orders;

    private array $ids = [];

    private bool $recording = false;

    /** @var list<array{0: string, 1: array, 2: float}> */
    private array $log = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('LAB_LOAD') !== '1') {
            $this->markTestSkipped('Load budgets run only with LAB_LOAD=1 against a database filled by lab:load-seed.');
        }

        if (in_array($this->name(), array_filter(explode(',', (string) getenv('LAB_PERF_SKIP'))), true)) {
            $this->markTestSkipped('skipped through LAB_PERF_SKIP');
        }
        $this->runs = max(3, (int) (getenv('LAB_PERF_RUNS') ?: 20));
        config(['inertia.testing.ensure_pages_exist' => false, 'lab.patient_search_per_minute' => 100000]);
        DB::listen(function ($q): void {
            if ($this->recording && ! preg_match('/^(savepoint|release savepoint|rollback to savepoint)/i', ltrim($q->sql))) {
                $this->log[] = [$q->sql, $q->bindings, $q->time];
            }
        });
        $company = DB::table('companies')->where('slug', 'load-lab-1')->first();
        if ($company === null) {
            $this->markTestSkipped('No load companies in this database (run php artisan lab:load-seed first).');
        }

        $this->companyId = $company->id;
        $this->owner = $this->asSystem(fn () => User::query()->where('email', 'owner1@load.test')->firstOrFail());
        $this->branchId = (string) $this->owner->default_branch_id;

        $this->patients = $this->asSystem(fn () => Patient::query()->where('company_id', $this->companyId)->inRandomOrder()->limit($this->runs)->get()->all());
        $this->orders = DB::select("SELECT o.id, o.patient_id, i.id AS invoice_id, r.id AS report_id FROM orders o
            JOIN invoices i ON i.order_id = o.id JOIN reports r ON r.order_id = o.id
            WHERE o.company_id = ? AND o.branch_id = ? AND o.status = 'completed' AND o.ordered_at > now() - interval '30 days' ORDER BY random() LIMIT ".$this->runs, [$this->companyId, $this->branchId]);
        $this->ids['account'] = DB::table('accounting_chart_of_accounts')->where('company_id', $this->companyId)->where('is_group', false)->orderBy('code')->value('id');
        $this->ids['department'] = DB::table('departments')->where('company_id', $this->companyId)->orderBy('sort_order')->value('id');
        $this->ids['test'] = DB::table('tests')->where('company_id', $this->companyId)->orderBy('sort_order')->value('id');
        $this->ids['shift_day'] = now()->subDays(2)->toDateString();
    }

    public static function tearDownAfterClass(): void
    {
        if (($path = getenv('LAB_PERF_REPORT')) && self::$report !== []) {
            $md = "| Path | p50 ms | p95 ms | max ms | queries | budget p95 ms | result |\n|---|---:|---:|---:|---:|---:|---|\n";
            foreach (self::$report as $name => $r) {
                $md .= sprintf("| %s | %.1f | %.1f | %.1f | %d | %d | %s |\n", $name, $r['p50'], $r['p95'], $r['max'], $r['queries'], $r['budget'], $r['p95'] <= $r['budget'] ? 'ok' : 'OVER');
            }
            file_put_contents($path, $md);
        }
        parent::tearDownAfterClass();
    }

    // ----------------------------------------------------------------------------------------------------------------- budgets

    public function test_patient_search_by_phone(): void
    {
        $this->budget('patient search: phone (blind index)', 150, 6, fn (int $i) => $this->fetch('/lab/patients/search?q='.urlencode($this->patients[$i]->phone)));
    }

    public function test_patient_search_by_cnic(): void
    {
        $this->budget('patient search: CNIC (blind index)', 150, 6, fn (int $i) => $this->fetch('/lab/patients/search?q='.urlencode($this->patients[$i]->cnic)));
    }

    public function test_patient_search_by_mrn(): void
    {
        $this->budget('patient search: MRN', 150, 6, fn (int $i) => $this->fetch('/lab/patients/search?q='.urlencode($this->patients[$i]->mrn)));
    }

    public function test_patient_search_by_name(): void
    {
        $this->budget('patient search: full name (trigram)', 150, 8, fn (int $i) => $this->fetch('/lab/patients/search?q='.urlencode($this->patients[$i]->name)));
    }

    public function test_patient_search_by_name_fragment(): void
    {
        $this->budget('patient search: 3-letter fragment', 150, 6, fn (int $i) => $this->fetch('/lab/patients/search?q='.urlencode(mb_substr($this->patients[$i]->name, 0, 3))));
    }

    public function test_orders_list_default(): void
    {
        $this->budget('orders list: default page 1', 150, 12, fn () => $this->fetch('/lab/orders'));
    }

    public function test_orders_list_filtered(): void
    {
        $from = now()->subDays(20)->toDateString();
        $this->budget('orders list: status + date range', 150, 12, fn () => $this->fetch("/lab/orders?filter[status]=completed&filter[from]={$from}&filter[priority]=urgent"));
    }

    public function test_orders_list_open_only(): void
    {
        $this->budget('orders list: open orders', 150, 12, fn () => $this->fetch('/lab/orders?filter[open]=1'));
    }

    public function test_orders_list_for_one_patient(): void
    {
        $this->budget('orders list: one patient', 150, 12, fn (int $i) => $this->fetch('/lab/orders?filter[patient_id]='.$this->orders[$i]->patient_id));
    }

    public function test_orders_list_deep_page(): void
    {
        // deep OFFSET pages read and discard 7,500 rows (keyset mode, ?cursor=, is the answer for walking the list: see the next test); the budget is looser on purpose
        $this->budget('orders list: page 300', 250, 12, fn () => $this->fetch('/lab/orders?page=300'));
    }

    public function test_orders_list_cursor_page(): void
    {
        $first = $this->asOwner()->getJson('/lab/orders?cursor=')->json();
        $cursor = $first['orders']['next_cursor'] ?? null;
        $this->assertNotNull($cursor, 'cursor mode must hand out next_cursor');
        $this->budget('orders list: cursor (keyset) page 2', 150, 12, fn () => $this->fetch('/lab/orders?cursor='.urlencode($cursor)));
    }

    public function test_worklist(): void
    {
        $this->budget('worklist: default', 150, 12, fn () => $this->fetch('/lab/worklist'));
        $this->budget('worklist: to verify', 150, 12, fn () => $this->fetch('/lab/worklist?filter[stage]=to_verify'));
        $this->budget('worklist: department + to enter', 150, 12, fn () => $this->fetch('/lab/worklist?filter[stage]=to_enter&filter[department_id]='.$this->ids['department']));
    }

    public function test_result_sheet_and_order_detail(): void
    {
        $this->budget('result sheet load', 150, 14, fn (int $i) => $this->fetch('/lab/orders/'.$this->orders[$i]->id.'/results'));
        $this->budget('order detail', 150, 14, fn (int $i) => $this->fetch('/lab/orders/'.$this->orders[$i]->id));
        $this->budget('invoice list', 150, 12, fn () => $this->fetch('/lab/invoices'));
        $this->budget('invoice detail', 150, 12, fn (int $i) => $this->fetch('/lab/invoices/'.$this->orders[$i]->invoice_id));
    }

    public function test_report_data(): void
    {
        $this->budget('reports list', 150, 12, fn () => $this->fetch('/reports/list'));
        $this->budget('report data (show)', 150, 14, fn (int $i) => $this->fetch('/reports/'.$this->orders[$i]->report_id));
    }

    public function test_dashboard(): void
    {
        $this->budget('dashboard (summary tables)', 350, 14, fn () => $this->fetch('/admin/api/dashboard'));
        $this->budget('dashboard 30-day range', 350, 14, fn () => $this->fetch('/admin/api/dashboard?from='.now()->subDays(30)->toDateString().'&to='.now()->toDateString()));
    }

    public function test_accounting_reports(): void
    {
        $from = now()->subMonths(6)->toDateString();
        $to = now()->toDateString();
        $this->budget('trial balance (6 months)', 250, 6, fn () => $this->fetch("/accounting/reports/trial-balance?from={$from}&to={$to}"));
        $this->budget('income statement (6 months)', 250, 8, fn () => $this->fetch("/accounting/reports/income-statement?from={$from}&to={$to}"));
        $this->budget('balance sheet', 250, 8, fn () => $this->fetch("/accounting/reports/balance-sheet?as_of={$to}"));
        $this->budget('account statement / ledger (1 account, 1 month)', 250, 6, fn () => $this->fetch('/accounting/reports/account-statement?account_id='.$this->ids['account'].'&from='.now()->subMonth()->toDateString()."&to={$to}"));
        $this->budget('journal entries list', 150, 8, fn () => $this->fetch('/accounting/journal-entries'));
    }

    public function test_appointment_calendar(): void
    {
        $this->budget('appointment calendar (day)', 150, 14, fn (int $i) => $this->fetch('/appointments/calendar?date='.now()->addDays($i % 10)->toDateString()));
    }

    public function test_stock_and_inventory(): void
    {
        $this->budget('stock levels', 150, 8, fn () => $this->fetch('/admin/api/inventory/stock'));
        $this->budget('stock batches', 150, 8, fn () => $this->fetch('/admin/api/inventory/batches'));
        $this->budget('stock movements', 150, 8, fn () => $this->fetch('/admin/api/inventory/movements'));
        $this->budget('stock alerts (reorder / expiry)', 150, 8, fn () => $this->fetch('/admin/api/inventory/alerts'));
    }

    public function test_notifications(): void
    {
        $this->budget('notifications: unread count (polled every 20-30 s)', 60, 6, fn () => $this->fetch('/lab/notifications/unread-count'));
        $this->budget('notifications: inbox', 150, 8, fn () => $this->fetch('/lab/notifications'));
    }

    public function test_audit_log_views(): void
    {
        $company = $this->companyId;
        $order = $this->orders[0]->id;
        $user = $this->owner->id;
        // there is no audit screen route yet: these are the two query shapes an audit viewer needs (record history, company/user timeline)
        $this->budget('audit: history of one record', 100, 3, function (int $i) use ($company) {
            $o = $this->orders[$i]->id;
            DB::select("select * from audit_logs where company_id = ? and auditable_type = 'App\\Models\\Order\\Order' and auditable_id = ? order by created_at desc limit 50", [$company, $o]);
        }, http: false);
        $this->budget('audit: company timeline page 1', 100, 3, function () use ($company) {
            DB::select('select * from audit_logs where company_id = ? order by created_at desc, id desc limit 50', [$company]);
        }, http: false);
        $this->budget('audit: one user, last 30 days', 100, 3, function () use ($company) {
            DB::select('select * from audit_logs where company_id = ? and user_id = (select id from users where company_id = ? limit 1 offset 2) and created_at > now() - interval \'30 days\' order by created_at desc limit 50', [$company, $company]);
        }, http: false);
        $this->assertNotEmpty($order.$user);
    }

    // ----------------------------------------------------------------------------------------------------------------- harness

    private function asOwner(): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        app(CurrentTenant::class)->setBranchId(null);
        RateLimiter::clear('patient-search|'.$this->owner->getKey());

        return $this->actingAs($this->owner)->withHeaders(['Accept' => 'application/json']);
    }

    private function fetch(string $uri): void
    {
        $this->asOwner()->get($uri)->assertOk();
    }

    /** Run $call(iteration) RUNS times (after one warm-up), assert p95 and the query count, remember the row for the report. */
    private function budget(string $name, int $p95Ms, int $maxQueries, Closure $call, bool $http = true): void
    {
        Cache::flush(); // fresh rate-limiter window (accounting reports allow 60/min)
        $call(0); // warm-up: plan cache, opcache, shared buffers, permission cache

        $times = [];
        $queries = 0;
        $captured = [];
        for ($i = 0; $i < $this->runs; $i++) {
            $this->log = [];
            $this->recording = true;
            $t = hrtime(true);
            $call($i);
            $times[] = (hrtime(true) - $t) / 1e6;
            $this->recording = false;
            $queries = max($queries, count($this->log));
            if ($i === 1) {
                $captured = $this->log;
            }
        }

        sort($times);
        $p95 = $times[(int) ceil(0.95 * count($times)) - 1];
        self::$report[$name] = ['p50' => $times[(int) (count($times) / 2)], 'p95' => $p95, 'max' => end($times), 'queries' => $queries, 'budget' => $p95Ms, 'rows' => 0];

        if (getenv('LAB_PERF_EXPLAIN') === '1') {
            $this->explain($name, $captured);
        }

        if (getenv('LAB_PERF_SOFT') === '1') {
            return; // baseline run: record everything, assert nothing
        }

        $this->assertLessThanOrEqual($p95Ms, $p95, sprintf('%s: p95 %.1f ms exceeds the %d ms budget (p50 %.1f, max %.1f)', $name, $p95, $p95Ms, self::$report[$name]['p50'], end($times)));
        $this->assertLessThanOrEqual($maxQueries, $queries, "{$name}: {$queries} queries, budget {$maxQueries}");
    }

    /** @param  list<array{0: string, 1: array, 2: float}>  $queries */
    private function explain(string $name, array $queries): void
    {
        $dir = storage_path('perf/explain');
        @mkdir($dir, 0775, true);
        $out = "# {$name}\n\n";
        foreach ($queries as [$sql, $bindings, $ms]) {
            if ($ms < 2.0 || ! preg_match('/^\s*(select|with)/i', $sql)) {
                continue;
            }
            $plan = collect(DB::select('EXPLAIN (ANALYZE, BUFFERS) '.$sql, $bindings))->map(fn ($r) => array_values((array) $r)[0])->implode("\n");
            $out .= sprintf("-- %.1f ms\n%s\n\n%s\n\n", $ms, $sql, $plan);
        }
        file_put_contents($dir.'/'.preg_replace('/[^a-z0-9]+/i', '_', strtolower($name)).'.txt', $out);
    }
}
