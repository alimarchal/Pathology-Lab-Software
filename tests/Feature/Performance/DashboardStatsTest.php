<?php

namespace Tests\Feature\Performance;

use App\Jobs\RefreshDailyStats;
use App\Models\Branch;
use App\Models\Catalog\Test as CatalogTest;
use App\Models\Lab\Department;
use App\Models\Order\Order;
use App\Models\Party\Patient;
use App\Models\Stats\DailyBranchStat;
use App\Models\Stats\DailyDepartmentStat;
use App\Models\User;
use App\Services\DailyStatsRefresher;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CountsQueries;
use Tests\TestCase;

class DashboardStatsTest extends TestCase
{
    use CountsQueries, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->createLab('Stats Lab');
    }

    /** One day of activity: 2 orders (1 cancelled), 3 test lines, 1 invoice with discount, 1 payment, 1 refund, 1 critical result. */
    private function seedDay(): array
    {
        $co = $this->lab['company']->id;
        $br = $this->lab['branch']->id;
        $noon = CarbonImmutable::now('Asia/Karachi')->startOfDay()->addHours(12);

        $dept = $this->asSystem(fn () => Department::factory()->state(['company_id' => $co])->create());
        $test = $this->asSystem(fn () => CatalogTest::factory()->state(['company_id' => $co, 'department_id' => $dept->id])->create());
        $patient = $this->asSystem(fn () => Patient::factory()->forBranch($this->lab['branch'])->create());

        $o1 = $this->asSystem(fn () => Order::factory()->forBranch($this->lab['branch'])->create(['patient_id' => $patient->id]));
        $o2 = $this->asSystem(fn () => Order::factory()->forBranch($this->lab['branch'])->create(['patient_id' => $patient->id]));
        DB::table('orders')->whereIn('id', [$o1->id, $o2->id])->update(['ordered_at' => $noon]);
        DB::table('orders')->where('id', $o2->id)->update(['status' => 'cancelled', 'cancelled_at' => $noon]);

        $items = [];
        foreach ([$o1->id, $o1->id] as $i => $orderId) {
            $t = $i === 0 ? $test : $this->asSystem(fn () => CatalogTest::factory()->state(['company_id' => $co, 'department_id' => $dept->id])->create());
            $items[] = $this->ins('order_items', ['company_id' => $co, 'order_id' => $orderId, 'item_type' => 'test', 'test_id' => $t->id, 'list_price' => 500, 'discount_amount' => 0, 'status' => $i === 0 ? 'approved' : 'in_progress', 'tat_due_at' => $i === 0 ? $noon->addHour() : now()->addDay()]);
        }
        $items[] = $this->ins('order_items', ['company_id' => $co, 'order_id' => $o2->id, 'item_type' => 'test', 'test_id' => $test->id, 'list_price' => 300, 'discount_amount' => 0, 'status' => 'cancelled']);

        $param = $this->makeParameter($this->lab, $test);
        $user = $this->lab['owner']->id;
        $this->ins('results', ['company_id' => $co, 'order_item_id' => $items[0], 'parameter_id' => $param->id, 'value_numeric' => 7.9, 'flag' => 'critical_high', 'status' => 'approved',
            'entered_by' => $user, 'entered_at' => $noon->addHour(), 'verified_by' => $user, 'verified_at' => $noon->addHour(), 'approved_by' => $user, 'approved_at' => $noon->addHours(2),
            'critical_notified_at' => $noon->addHour(), 'critical_notified_by' => $user, 'critical_notified_to' => 'Dr X']);

        $inv = $this->ins('invoices', ['company_id' => $co, 'branch_id' => $br, 'invoice_no' => 'INV-1', 'order_id' => $o1->id, 'patient_id' => $patient->id, 'status' => 'issued', 'issued_at' => $noon, 'subtotal' => 1000, 'discount_total' => 100]);
        $pay = $this->ins('payments', ['company_id' => $co, 'branch_id' => $br, 'receipt_no' => 'R-1', 'invoice_id' => $inv, 'patient_id' => $patient->id, 'method' => 'card', 'amount' => 900, 'received_at' => $noon, 'received_by' => $user]);
        $this->ins('refunds', ['company_id' => $co, 'branch_id' => $br, 'refund_no' => 'RF-1', 'payment_id' => $pay, 'method' => 'card', 'amount' => 50, 'reason' => 'test', 'refunded_at' => $noon, 'created_by' => $user, 'approved_by' => $this->staff($this->lab, 'Accountant')->id]);

        return ['dept' => $dept, 'noon' => $noon];
    }

    public function test_refresh_builds_branch_and_department_rows_from_the_source_tables(): void
    {
        $ctx = $this->seedDay();
        $today = CarbonImmutable::now('Asia/Karachi')->startOfDay();

        $counts = app(DailyStatsRefresher::class)->refresh($this->lab['company']->id, $today, $today);
        $this->assertSame(['branch_rows' => 1, 'department_rows' => 1], $counts);

        $this->actingAs($this->lab['owner']);
        $b = DailyBranchStat::query()->sole();
        $this->assertSame($today->toDateString(), $b->stat_date->toDateString());
        $this->assertSame(2, $b->orders_count);
        $this->assertSame(1, $b->orders_cancelled);
        $this->assertSame(2, $b->tests_ordered, 'cancelled lines are not counted');
        $this->assertSame(1, $b->critical_results);
        $this->assertSame(1, $b->invoices_issued);
        $this->assertSame('1000.00', $b->gross_amount);
        $this->assertSame('100.00', $b->discount_amount);
        $this->assertSame('900.00', $b->net_amount);
        $this->assertSame('900.00', $b->collected_amount);
        $this->assertSame('50.00', $b->refunded_amount);
        $this->assertGreaterThanOrEqual(1, $b->patients_registered);

        $d = DailyDepartmentStat::query()->sole();
        $this->assertSame($ctx['dept']->id, $d->department_id);
        $this->assertSame(2, $d->items_ordered);
        $this->assertSame(1, $d->items_approved);
        $this->assertSame('1000.00', $d->revenue);
        $this->assertSame('120.0', $d->avg_tat_minutes, 'ordered at noon, released 14:00');
        $this->assertSame(1, $d->tat_breaches, 'only the line released after its due time breaches; the in-progress line is not yet due');
    }

    public function test_refresh_is_idempotent_and_replaces_rows_instead_of_adding(): void
    {
        $this->seedDay();
        $today = CarbonImmutable::now('Asia/Karachi')->startOfDay();
        $svc = app(DailyStatsRefresher::class);

        $svc->refresh($this->lab['company']->id, $today, $today);
        $svc->refresh($this->lab['company']->id, $today->subDays(3), $today);
        $svc->refresh($this->lab['company']->id, $today->subDays(3), $today);

        $this->assertSame(1, DB::table('daily_branch_stats')->count());
        $this->assertSame(1, DB::table('daily_department_stats')->count());

        // a source row removed/changed shows up on the next refresh
        DB::table('orders')->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        $svc->refresh($this->lab['company']->id, $today, $today);
        $this->assertSame(2, DB::table('daily_branch_stats')->value('orders_cancelled'));
    }

    public function test_companies_never_leak_into_each_other_and_the_job_covers_all_of_them(): void
    {
        $this->seedDay();
        $other = $this->createLab('Quiet Lab');

        RefreshDailyStats::dispatchSync(1);

        $this->assertSame(1, DB::table('daily_branch_stats')->where('company_id', $this->lab['company']->id)->count());
        $this->assertSame(0, DB::table('daily_branch_stats')->where('company_id', $other['company']->id)->count());

        $this->actingAs($other['owner']);
        $this->assertSame(0, DailyBranchStat::query()->count());
    }

    public function test_the_refresh_is_scheduled_and_the_dashboard_read_is_a_single_cheap_query(): void
    {
        $names = collect(app(Schedule::class)->events())->map(fn ($e) => $e->description)->all();
        $this->assertContains('refresh-daily-stats', $names);
        $this->assertContains('refresh-daily-stats-week', $names);

        $this->seedDay();
        $today = CarbonImmutable::now('Asia/Karachi')->startOfDay();
        app(DailyStatsRefresher::class)->refresh($this->lab['company']->id, $today, $today);
        $this->actingAs($this->lab['owner']);

        $this->assertQueryCountAtMost(1, fn () => DailyBranchStat::query()->whereBetween('stat_date', [$today->subDays(30)->toDateString(), $today->toDateString()])->get());
    }

    public function test_lazy_loading_is_forbidden_outside_production_and_the_helper_counts_queries(): void
    {
        $this->assertTrue(Model::preventsLazyLoading());

        $this->seedDay();
        $this->actingAs($this->lab['owner']);

        $orders = Order::query()->get();
        $this->assertGreaterThan(1, $orders->count());

        try {
            $orders->first()->patient;
            $this->fail('lazy loading must throw');
        } catch (LazyLoadingViolationException) {
            $this->addToAssertionCount(1);
        }

        // eager loading is the way: 2 queries for any number of orders
        $this->assertSame(2, $this->countQueries(fn () => Order::query()->with('patient')->get()->each(fn ($o) => $o->patient?->name)));
    }

    /** @return array<string, mixed> */
    private function dash(User $u, string $qs = ''): array
    {
        $today = CarbonImmutable::now('Asia/Karachi')->toDateString();

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        app(CurrentTenant::class)->setBranchId(null);

        return $this->actingAs($u)->getJson("/admin/api/dashboard?insights=1&from={$today}&to={$today}{$qs}")->assertOk()->json();
    }

    public function test_added_series_are_built_from_real_rows_and_exclude_voids_and_refunds(): void
    {
        $ctx = $this->seedDay();
        $co = $this->lab['company']->id;
        $br = $this->lab['branch']->id;
        $user = $this->lab['owner']->id;
        $noon = $ctx['noon'];
        $patient = Patient::query()->withoutGlobalScopes()->where('company_id', $co)->first();
        // a voided card payment and a cheque payment (cash needs a shift, so use cheque)
        $this->ins('payments', ['company_id' => $co, 'branch_id' => $br, 'receipt_no' => 'R-V', 'patient_id' => $patient->id, 'method' => 'cheque', 'amount' => 777, 'status' => 'void', 'voided_at' => $noon, 'voided_by' => $user, 'void_reason' => 'x', 'received_at' => $noon, 'received_by' => $user]);
        $this->ins('payments', ['company_id' => $co, 'branch_id' => $br, 'receipt_no' => 'R-2', 'patient_id' => $patient->id, 'method' => 'bank_transfer', 'amount' => 400, 'received_at' => $noon, 'received_by' => $user]);

        $s = $this->dash($this->lab['owner'])['sections'];

        $mix = collect($s['payment_mix'])->keyBy('method');
        $this->assertEquals(850.0, $mix['card']['amount'], '900 paid minus the 50 refund');
        $this->assertEquals(400.0, $mix['bank_transfer']['amount']);
        $this->assertArrayNotHasKey('cheque', $mix->all(), 'voided payments never count');

        $this->assertSame([1, 1], array_column($s['top_tests'], 'count'), 'two live test lines; the cancelled order and line do not count');
        $this->assertEquals(1000.0, array_sum(array_column($s['top_tests'], 'revenue')));
        $this->assertSame(['collected', 'received', 'resulted', 'approved', 'released'], array_keys($s['funnel']));
        $this->assertSame(1, $s['funnel']['resulted']);
        $this->assertSame(1, $s['funnel']['approved']);
        $this->assertNotNull($s['tat_median']);
        $this->assertEquals(2.0, $s['tat_median']['hours'], 'ordered at noon, approved 14:00');
        $this->assertArrayNotHasKey('branch_compare', $s, 'a one-branch company has nothing to compare');
    }

    public function test_branch_comparison_shows_for_multi_branch_owners_only_and_other_companies_never_leak(): void
    {
        $this->seedDay();
        $co = $this->lab['company']->id;
        $north = $this->asSystem(fn () => Branch::factory()->state(['company_id' => $co])->create(['code' => 'NORTH', 'name' => 'North Branch']));
        $today = CarbonImmutable::now('Asia/Karachi')->startOfDay();
        app(DailyStatsRefresher::class)->refresh($co, $today, $today);

        $other = $this->createLab('Other Lab');

        $s = $this->dash($this->lab['owner'])['sections'];
        $this->assertCount(2, $s['branch_compare'], 'every accessible branch is listed');
        $this->assertContains($north->id, array_column($s['branch_compare'], 'id'));
        $row = collect($s['branch_compare'])->firstWhere('id', $this->lab['branch']->id);
        $this->assertSame(1, $row['orders']);
        $this->assertEquals(900.0, $row['revenue']);

        $o = $this->dash($other['owner'])['sections'];
        $this->assertSame([], $o['payment_mix']);
        $this->assertSame([], $o['top_tests']);
        $this->assertSame(0, $o['funnel']['approved']);
        $this->assertNull($o['tat_median']);
        $this->assertArrayNotHasKey('branch_compare', $o);

        // a receptionist bound to one branch never gets the comparison, nor the finance series
        $rec = $this->staff($this->lab, 'Receptionist');
        $rs = $this->dash($rec)['sections'];
        $this->assertArrayNotHasKey('branch_compare', $rs);
        $this->assertArrayNotHasKey('payment_mix', $rs);
    }

    public function test_series_are_gated_by_permission_and_cost_one_statement_each(): void
    {
        $this->seedDay();
        $tech = $this->staff($this->lab, 'Technician');
        $ts = $this->dash($tech)['sections'];
        $this->assertArrayNotHasKey('payment_mix', $ts);
        $this->assertArrayNotHasKey('branch_compare', $ts);
        foreach (($ts['top_tests'] ?? []) as $t) {
            $this->assertArrayNotHasKey('revenue', $t, 'test revenue is a finance figure');
        }

        $n = $this->countQueries(fn () => $this->dash($this->lab['owner']));
        $this->assertLessThanOrEqual(22, $n);
    }
}
