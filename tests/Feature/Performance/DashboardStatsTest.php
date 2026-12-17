<?php

namespace Tests\Feature\Performance;

use App\Jobs\RefreshDailyStats;
use App\Models\Catalog\Test as CatalogTest;
use App\Models\Lab\Department;
use App\Models\Order\Order;
use App\Models\Party\Patient;
use App\Models\Stats\DailyBranchStat;
use App\Models\Stats\DailyDepartmentStat;
use App\Services\DailyStatsRefresher;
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
}
