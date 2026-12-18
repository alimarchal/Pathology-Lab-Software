<?php

namespace Tests\Feature\Mis;

use App\Services\Mis\MisCatalog;
use App\Services\Mis\MisReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\BuildsMisScenario;
use Tests\TestCase;

/** MIS report library on a complete two-company, three-branch trading period (see BuildsMisScenario for every figure). */
class MisReportsTest extends TestCase
{
    use BuildsMisScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMis();
    }

    protected function tearDown(): void
    {
        $this->misDown();
        parent::tearDown();
    }

    private function rows(array $d, string $col): array
    {
        return array_column($d['rows'], $col);
    }

    /** @return array<string, array<string, mixed>> rows keyed by one column */
    private function by(array $d, string $col): array
    {
        return array_column($d['rows'], null, $col);
    }

    // ---- access ---------------------------------------------------------------------------------------------------------------------

    public function test_hub_lists_exactly_the_reports_each_role_may_open(): void
    {
        $count = fn ($user) => collect($this->actingAs($user)->get('/mis')->assertOk()->viewData('page')['props']['reports'])->pluck('key')->all();

        $this->flushSession();
        $all = array_keys(MisCatalog::all());
        $this->assertEqualsCanonicalizing($all, $count($this->m['A']['owner']), 'owner sees every report');

        $this->flushSession();
        $acct = $count($this->m['accountant']);
        $this->assertContains('daily-collection', $acct);
        $this->assertNotContains('stock', $acct, 'stock needs stock.view, which accountants do not hold');

        $this->flushSession();
        $rec = $count($this->m['recA1']);
        $this->assertContains('tat-department', $rec);
        $this->assertNotContains('daily-collection', $rec, 'money reports need analytics.financial');
        $this->assertNotContains('revenue-branch', $rec);

        $this->flushSession();
        $this->actingAs($this->m['storeKeeper'])->get('/mis')->assertForbidden(); // neither reports.view nor analytics.view
    }

    public function test_money_reports_are_closed_to_staff_without_the_financial_permission_and_unknown_reports_are_404(): void
    {
        $this->mis($this->m['recA1'], 'daily-collection')->assertForbidden();
        $this->mis($this->m['recA1'], 'revenue-branch')->assertForbidden();
        $this->mis($this->m['recA1'], 'tat-department')->assertOk();
        $this->mis($this->m['storeKeeper'], 'tat-department')->assertForbidden();
        $this->mis($this->m['A']['owner'], 'no-such-report')->assertNotFound();
        $this->flushSession();
        $this->actingAs($this->m['recA1'])->get('/mis/daily-collection/export')->assertForbidden();
        auth()->logout();
        $this->flushSession();
        $this->get('/mis')->assertRedirect('/login');
    }

    public function test_report_pages_render_for_permitted_users(): void
    {
        $this->actingAs($this->m['A']['owner'])->get('/mis/daily-collection')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Mis/Report')->where('report.key', 'daily-collection')->has('report.columns')->has('branches', 2));
    }

    // ---- money ----------------------------------------------------------------------------------------------------------------------

    public function test_daily_collection_splits_by_day_cashier_and_method_with_exact_totals(): void
    {
        $d = $this->misData($this->m['A']['owner'], 'daily-collection');
        $t = $d['totals'];

        $this->assertSame(['cash' => '1300.00', 'card' => '200.00', 'bank_transfer' => '900.00', 'wallet' => '300.00', 'collected' => '2700.00', 'refunded' => '100.00', 'net' => '2600.00'],
            array_intersect_key($t, array_flip(['cash', 'card', 'bank_transfer', 'wallet', 'collected', 'refunded', 'net'])));
        $this->assertSame('0.00', $t['cheque']);

        // a voided receipt never counts: the 999 cash receipt is not in the figures
        $day10 = collect($d['rows'])->where('day', '2026-12-10')->values();
        $this->assertCount(1, $day10);
        $this->assertSame(['cashier' => $this->m['rida']->name, 'cash' => '1200.00', 'collected' => '1200.00', 'net' => '1200.00'], array_intersect_key($day10[0], array_flip(['cashier', 'cash', 'collected', 'net'])));

        $day11 = collect($d['rows'])->where('day', '2026-12-11');
        $this->assertSame(['1100.00' => 1], ['1100.00' => $day11->where('cashier', $this->m['second']->name)->count() + 0 ? 1 : 0] + [], 'sanity');
        $second = $day11->firstWhere('cashier', $this->m['second']->name);
        $this->assertSame(['100.00', '200.00', '300.00'], [$second['cash'], $second['card'], $second['collected']]);

        // the refund is shown against the day and cashier that gave it
        $r = collect($d['rows'])->firstWhere('day', '2026-12-13');
        $this->assertSame(['0.00', '100.00', '-100.00'], [$r['collected'], $r['refunded'], $r['net']]);
    }

    public function test_daily_collection_is_branch_aware(): void
    {
        $a1 = $this->misData($this->m['A']['owner'], 'daily-collection', ['branch_ids' => $this->m['a1']->id]);
        $a2 = $this->misData($this->m['A']['owner'], 'daily-collection', ['branch_ids' => $this->m['a2']->id]);
        $this->assertSame(['1800.00', '100.00'], [$a1['totals']['collected'], $a1['totals']['refunded']]);
        $this->assertSame(['900.00', '0.00'], [$a2['totals']['collected'], $a2['totals']['refunded']]);
    }

    public function test_shift_reconciliation_matches_cash_taken_with_what_was_counted(): void
    {
        $d = $this->misData($this->m['A']['owner'], 'shift-reconciliation');
        $rows = $this->by($d, 'cashier');
        $closed = $rows[$this->m['rida']->name];
        $this->assertSame(['closed', '5000.00', '1200.00', '0.00', '6200.00', '6150.00', '-50.00'], [$closed['status'], $closed['opening_cash'], $closed['cash_in'], $closed['cash_out'], $closed['expected'], $closed['counted'], $closed['variance']]);

        $open = $rows[$this->m['second']->name];
        $this->assertSame('open', $open['status']);
        $this->assertSame(['2000.00', '100.00', '100.00', '200.00', '2000.00'], [$open['opening_cash'], $open['cash_in'], $open['cash_out'], $open['other_in'], $open['expected']], 'open shift: expected = opening + cash in - cash out');
        $this->assertNull($open['counted']);
        $this->assertNull($open['variance']);
        $this->assertSame('-50.00', $d['totals']['variance']);
    }

    public function test_refunds_list_every_refund_with_who_gave_and_approved_it(): void
    {
        $d = $this->misData($this->m['A']['owner'], 'refunds');
        $this->assertCount(1, $d['rows']);
        $r = $d['rows'][0];
        $this->assertSame(['RF-1', 'cash', '100.00', 'Test cancelled by patient', $this->m['second']->name, $this->m['A']['owner']->name, '2026-12-13'], [$r['refund_no'], $r['method'], $r['amount'], $r['reason'], $r['cashier'], $r['approved_by'], $r['day']]);
        $this->assertSame('100.00', $d['totals']['amount']);
        $this->assertSame([], $this->misData($this->m['A']['owner'], 'refunds', ['from' => '2026-12-01', 'to' => '2026-12-12'])['rows']);
    }

    public function test_discounts_and_waivers_count_each_amount_once_and_skip_revoked_waivers(): void
    {
        $d = $this->misData($this->m['A']['owner'], 'discounts');
        $by = collect($d['rows'])->groupBy('entry')->map(fn ($g) => $g->sum(fn ($r) => (float) $r['amount']));
        $this->assertEqualsWithDelta(50, $by['discount'], 0.001);
        $this->assertEqualsWithDelta(100, $by['waiver'], 0.001);
        $this->assertSame('150.00', $d['totals']['amount']);
        $this->assertCount(2, $d['rows'], 'the revoked 77 waiver is not listed');
        $this->assertEqualsCanonicalizing([['key' => 'discount', 'amount' => '50.00'], ['key' => 'waiver', 'amount' => '100.00']], $d['breakdown']);
        $this->assertSame('Charity ward', collect($d['rows'])->firstWhere('entry', 'waiver')['reason']);
    }

    public function test_outstanding_dues_age_patient_and_corporate_balances(): void
    {
        $d = $this->misData($this->m['A']['owner'], 'outstanding-dues');
        $by = $this->by($d, 'party');
        $this->assertCount(2, $d['rows']);
        $p = $by['Patient Two'];
        $this->assertSame(['patient', '150.00', '150.00'], [$p['party_type'], $p['balance'], $p['b_1_30']], 'issued 11 Dec, no due date: 5 days old at 16 Dec');
        $c = $by['ACME Industries'];
        $this->assertSame(['corporate', '500.00', '500.00', '0.00'], [$c['party_type'], $c['balance'], $c['b_1_30'], $c['b_current']], 'due 1 Dec: 15 days overdue at 16 Dec');
        $this->assertSame('650.00', $d['totals']['balance']);

        $this->assertSame(['ACME Industries'], $this->rows($this->misData($this->m['A']['owner'], 'outstanding-dues', ['party' => 'corporate']), 'party'));
        $this->assertSame(['Patient Two'], $this->rows($this->misData($this->m['A']['owner'], 'outstanding-dues', ['party' => 'patient']), 'party'));
        $this->assertSame(['Patient Two'], $this->rows($this->misData($this->m['A']['owner'], 'outstanding-dues', ['branch_ids' => $this->m['a1']->id]), 'party'));

        // as of an earlier date the 11 Dec invoice did not exist yet
        $early = $this->misData($this->m['A']['owner'], 'outstanding-dues', ['from' => '2026-12-01', 'to' => '2026-12-10']);
        $this->assertSame([], $early['rows']);
    }

    // ---- sales ----------------------------------------------------------------------------------------------------------------------

    public function test_revenue_by_branch_live_has_exact_figures(): void
    {
        $d = $this->misData($this->m['A']['owner'], 'revenue-branch');
        $this->assertSame('live', $d['source']);
        $b = $this->by($d, 'branch');
        $pick = fn (array $r) => array_map(fn ($k) => $r[$k], ['orders', 'tests', 'gross', 'discount', 'net', 'collected', 'refunded']);
        $this->assertSame([3, 5, '2000.00', '50.00', '1950.00', '1800.00', '100.00'], $pick($b[$this->m['a1']->name]), 'A1: three real orders (the cancelled one is not counted), five non-cancelled test lines');
        $this->assertSame([2, 3, '1400.00', '0.00', '1400.00', '900.00', '0.00'], $pick($b[$this->m['a2']->name]));
        $this->assertSame([5, 8, '3400.00', '50.00', '3350.00', '2700.00', '100.00'], $pick($d['totals']));
    }

    public function test_summary_tables_give_the_same_answer_as_the_live_tables(): void
    {
        $live = $this->misData($this->m['A']['owner'], 'revenue-branch');
        $liveDept = $this->misData($this->m['A']['owner'], 'revenue-department');
        $liveTrend = $this->misData($this->m['A']['owner'], 'volume-trend');

        $this->refreshStats($this->m['A']['company']->id);

        $sum = $this->misData($this->m['A']['owner'], 'revenue-branch');
        $this->assertSame('summary', $sum['source']);
        $this->assertSame($live['rows'], $sum['rows']);
        $this->assertSame($live['totals'], $sum['totals']);
        $this->assertNotNull($sum['refreshed_at']);
        $this->assertSame($liveDept['rows'], $this->misData($this->m['A']['owner'], 'revenue-department')['rows']);
        $this->assertSame($liveTrend['rows'], $this->misData($this->m['A']['owner'], 'volume-trend')['rows']);

        // the screen can force the live tables
        $this->assertSame('live', $this->misData($this->m['A']['owner'], 'revenue-branch', ['live' => 1])['source']);

        // proof the summary is really what was read: change a base row after the refresh, the summary figure stays, the live one moves
        $this->asSystem(fn () => DB::table('daily_branch_stats')->where('branch_id', $this->m['a1']->id)->where('stat_date', '2026-12-10')->update(['gross_amount' => 5000]));
        $this->assertSame('7200.00', $this->misData($this->m['A']['owner'], 'revenue-branch')['totals']['gross']);
        $this->assertSame('3400.00', $this->misData($this->m['A']['owner'], 'revenue-branch', ['live' => 1])['totals']['gross']);
    }

    public function test_mixed_window_uses_summary_for_covered_days_and_live_for_the_rest(): void
    {
        $this->refreshStats($this->m['A']['company']->id, '2026-12-10', '2026-12-12');   // only the first three days are summarised
        $d = $this->misData($this->m['A']['owner'], 'revenue-branch', ['to' => '2026-12-18']);
        $this->assertSame('mixed', $d['source']);
        $this->assertSame(['from' => '2026-12-10', 'to' => '2026-12-12'], $d['covered']);
        $this->assertSame(['3400.00', '2700.00', '100.00'], [$d['totals']['gross'], $d['totals']['collected'], $d['totals']['refunded']]);
        $this->assertSame($this->misData($this->m['A']['owner'], 'revenue-branch', ['to' => '2026-12-18', 'live' => 1])['totals'], $d['totals']);
    }

    public function test_revenue_by_department_test_doctor_and_centre(): void
    {
        $dept = $this->by($this->misData($this->m['A']['owner'], 'revenue-department'), 'department');
        $this->assertSame([4, '1150.00', '34.3'], [$dept['Hematology']['items'], $dept['Hematology']['revenue'], $dept['Hematology']['share']]);
        $this->assertSame([4, '2200.00', '65.7'], [$dept['Biochemistry']['items'], $dept['Biochemistry']['revenue'], $dept['Biochemistry']['share']]);

        $tests = $this->misData($this->m['A']['owner'], 'revenue-test');
        $t = $this->by($tests, 'code');
        $this->assertSame([4, '1150.00', '287.50'], [$t['HB']['items'], $t['HB']['revenue'], $t['HB']['avg_price']]);
        $this->assertSame([2, '1800.00', '900.00'], [$t['LIP']['items'], $t['LIP']['revenue'], $t['LIP']['avg_price']]);
        $this->assertSame([2, '400.00'], [$t['GLU']['items'], $t['GLU']['revenue']]);
        $this->assertSame(['LIP', 'HB', 'GLU'], $this->rows($tests, 'code'), 'best seller first');
        $this->assertSame('3350.00', $tests['totals']['revenue']);
        $this->assertSame(['HB'], $this->rows($this->misData($this->m['A']['owner'], 'revenue-test', ['department_id' => $this->m['labA']['hem']->id]), 'code'));

        $doc = $this->by($this->misData($this->m['A']['owner'], 'revenue-doctor'), 'referrer');
        $this->assertSame([2, 3, '1500.00', 'doctor'], [$doc['Dr. Ahmed']['orders'], $doc['Dr. Ahmed']['items'], $doc['Dr. Ahmed']['revenue'], $doc['Dr. Ahmed']['kind']]);
        $this->assertSame([1, 2, '450.00', 'hospital'], [$doc['Dr. Bilal']['orders'], $doc['Dr. Bilal']['items'], $doc['Dr. Bilal']['revenue'], $doc['Dr. Bilal']['kind']]);
        $this->assertSame([2, 3, '1400.00'], [$doc['Self / no referrer']['orders'], $doc['Self / no referrer']['items'], $doc['Self / no referrer']['revenue']]);

        $centre = $this->by($this->misData($this->m['A']['owner'], 'revenue-centre'), 'centre');
        $this->assertSame([1, 2, '450.00'], [$centre['Gulberg Collection Point']['orders'], $centre['Gulberg Collection Point']['items'], $centre['Gulberg Collection Point']['revenue']]);
        $this->assertSame([4, 6, '2900.00'], [$centre['Main laboratory (no centre)']['orders'], $centre['Main laboratory (no centre)']['items'], $centre['Main laboratory (no centre)']['revenue']]);
    }

    public function test_referral_commission_summarises_unpaid_paid_and_cancelled(): void
    {
        $d = $this->misData($this->m['A']['owner'], 'referral-commission');
        $r = $this->by($d, 'referrer');
        $this->assertSame([2, '1500.00', '150.00', '0.00', '150.00', '0.00'], [$r['Dr. Ahmed']['lines'], $r['Dr. Ahmed']['basis'], $r['Dr. Ahmed']['comm_pending'], $r['Dr. Ahmed']['comm_paid'], $r['Dr. Ahmed']['comm_total'], $r['Dr. Ahmed']['comm_cancelled']]);
        $this->assertSame(['600.00', '0.00', '60.00', '60.00', '45.00'], [$r['Dr. Bilal']['basis'], $r['Dr. Bilal']['comm_pending'], $r['Dr. Bilal']['comm_paid'], $r['Dr. Bilal']['comm_total'], $r['Dr. Bilal']['comm_cancelled']], 'cancelled commission is not in basis or total');
        $this->assertSame(['210.00', '150.00', '60.00', '45.00'], [$d['totals']['comm_total'], $d['totals']['comm_pending'], $d['totals']['comm_paid'], $d['totals']['comm_cancelled']]);
    }

    // ---- lab ------------------------------------------------------------------------------------------------------------------------

    public function test_volume_trend_counts_each_day(): void
    {
        $d = $this->misData($this->m['A']['owner'], 'volume-trend');
        $day = $this->by($d, 'day');
        $this->assertSame([1, 0, 2, 1, 4], [$day['2026-12-10']['orders'], $day['2026-12-10']['cancelled'], $day['2026-12-10']['tests'], $day['2026-12-10']['critical'], $day['2026-12-10']['patients']], '10 Dec: o1 (2 tests, 1 critical result); all four patients of A were registered that morning');
        $this->assertSame([1, 1], [$day['2026-12-12']['orders'], $day['2026-12-12']['cancelled']]);
        $this->assertSame([2, 3, 0], [$day['2026-12-11']['orders'], $day['2026-12-11']['tests'], $day['2026-12-11']['critical']]);
        $this->assertSame(['2026-12-14', '2026-12-13', '2026-12-12', '2026-12-11'], array_slice($this->rows($d, 'day'), 0, 4), 'newest first');
        $this->assertSame(5, $d['totals']['orders']);
        $this->assertSame(1, $d['totals']['cancelled']);
    }

    public function test_tat_by_department_and_breach_list(): void
    {
        $d = $this->misData($this->m['A']['owner'], 'tat-department');
        $dept = $this->by($d, 'department');
        $this->assertSame([4, 190, 2, '50.0'], [$dept['Hematology']['items'], $dept['Hematology']['avg_tat'], $dept['Hematology']['breaches'], $dept['Hematology']['breach_pct']], 'released after 330, 120 and 120 minutes; one released 90 min late, one still open past its due time');
        $this->assertSame([4, 120, 1], [$dept['Biochemistry']['items'], $dept['Biochemistry']['avg_tat'], $dept['Biochemistry']['breaches']]);
        $this->assertSame([8, 3, '37.5'], [$d['totals']['items'], $d['totals']['breaches'], $d['totals']['breach_pct']]);

        $b = $this->misData($this->m['A']['owner'], 'tat-breaches');
        $this->assertCount(3, $b['rows']);
        $first = $b['rows'][0];
        $this->assertSame('A1-0003', $first['order_no'], 'worst first: HB of 12 Dec has been open since 14:00 that day');
        $this->assertNull($first['released_at']);
        $this->assertGreaterThan(5000, $first['late_min']);
        $released = collect($b['rows'])->firstWhere('order_no', 'A1-0001');
        $this->assertSame([90, 'Hemoglobin'], [$released['late_min'], $released['test']]);
        $this->assertSame(['A1-0003'], collect($this->misData($this->m['A']['owner'], 'tat-breaches', ['branch_ids' => $this->m['a1']->id, 'department_id' => $this->m['labA']['hem']->id])['rows'])->pluck('order_no')->diff(['A1-0001'])->values()->all());
    }

    public function test_tat_by_department_from_summary_matches_live_on_breaches_and_counts(): void
    {
        $live = $this->misData($this->m['A']['owner'], 'tat-department');
        $this->refreshStats($this->m['A']['company']->id);
        $sum = $this->misData($this->m['A']['owner'], 'tat-department');
        $this->assertSame('summary', $sum['source']);
        $this->assertSame($live['rows'], $sum['rows']);
        $this->assertSame($live['totals'], $sum['totals']);
    }

    public function test_pending_overdue_and_unreceived_samples(): void
    {
        $d = $this->misData($this->m['A']['owner'], 'pending-work');
        $this->assertEqualsCanonicalizing(['A1-0003', 'A2-0002'], $this->rows($d, 'order_no'));
        $this->assertSame(['in_progress'], array_unique($this->rows($d, 'status')));
        $this->assertCount(2, array_filter($this->rows($d, 'late_min'), fn ($m) => $m > 0));
        $this->assertSame(['A1-0003'], $this->rows($this->misData($this->m['A']['owner'], 'pending-work', ['branch_ids' => $this->m['a1']->id, 'overdue' => 1]), 'order_no'));
        $this->assertSame([], $this->misData($this->m['A']['owner'], 'pending-work', ['from' => '2026-12-10', 'to' => '2026-12-11'])['rows']);

        $s = $this->misData($this->m['A']['owner'], 'pending-samples');
        $this->assertEqualsCanonicalizing(['BC-COL-1', 'BC-PEN-1'], $this->rows($s, 'barcode'));
        $this->assertSame(['BC-COL-1'], $this->rows($this->misData($this->m['A']['owner'], 'pending-samples', ['branch_ids' => $this->m['a1']->id]), 'barcode'));
    }

    // ---- quality --------------------------------------------------------------------------------------------------------------------

    public function test_rejected_samples_name_the_reason(): void
    {
        $d = $this->misData($this->m['A']['owner'], 'rejected-samples');
        $this->assertCount(1, $d['rows']);
        $this->assertSame(['BC-REJ-1', 'Hemolyzed', 'yes', 'Clotted tube', '2026-12-12', 'A1-0003'], [$d['rows'][0]['barcode'], $d['rows'][0]['reason'], $d['rows'][0]['recollect'], $d['rows'][0]['note'], $d['rows'][0]['day'], $d['rows'][0]['order_no']]);
        $this->assertSame([], $this->misData($this->m['A']['owner'], 'rejected-samples', ['branch_ids' => $this->m['a2']->id])['rows']);
    }

    public function test_repeat_tests_find_the_same_test_again_within_its_warning_period(): void
    {
        $d = $this->misData($this->m['A']['owner'], 'repeat-tests');
        $this->assertCount(1, $d['rows']);
        $this->assertSame(['MIS-001', 'Hemoglobin', 2], [$d['rows'][0]['mrn'], $d['rows'][0]['test'], $d['rows'][0]['gap_days']]);
        $this->assertSame([], $this->misData($this->m['A']['owner'], 'repeat-tests', ['from' => '2026-12-10', 'to' => '2026-12-11'])['rows'], 'the repeat itself (12 Dec) is outside the window');
    }

    public function test_abnormal_and_critical_counts_per_department(): void
    {
        $d = $this->misData($this->m['A']['owner'], 'abnormal-critical');
        $dept = $this->by($d, 'department');
        $this->assertSame([3, 2, '66.7', 0, 0, 1], [$dept['Hematology']['results'], $dept['Hematology']['abnormal'], $dept['Hematology']['abnormal_pct'], $dept['Hematology']['critical'], $dept['Hematology']['notified'], $dept['Hematology']['amended']]);
        $this->assertSame([3, 1, 1, 1, 0], [$dept['Biochemistry']['results'], $dept['Biochemistry']['abnormal'], $dept['Biochemistry']['critical'], $dept['Biochemistry']['notified'], $dept['Biochemistry']['amended']]);
        $this->assertSame([6, 3, '50.0', 1, 1], [$d['totals']['results'], $d['totals']['abnormal'], $d['totals']['abnormal_pct'], $d['totals']['critical'], $d['totals']['amended']]);
    }

    // ---- store ----------------------------------------------------------------------------------------------------------------------

    public function test_stock_lists_low_expired_and_expiring_items_only(): void
    {
        $d = $this->misData($this->m['A']['owner'], 'stock');
        $s = $this->by($d, 'sku');
        $this->assertEqualsCanonicalizing(['GLV', 'RGT', 'TUB'], array_keys($s), 'saline is fine and stays off the list');
        $this->assertSame(['RGT', 'TUB', 'GLV'], array_keys($s), 'alphabetical by item name');
        $this->assertSame(['low', 30, 50], [$s['GLV']['stock_status'], $s['GLV']['on_hand'], $s['GLV']['reorder_level']]);
        $this->assertSame(['expired', 10, 0], [$s['RGT']['stock_status'], $s['RGT']['expired_qty'], $s['RGT']['on_hand']]);
        $this->assertSame(['expiring', 500, '2027-01-07'], [$s['TUB']['stock_status'], $s['TUB']['expiring_qty'], $s['TUB']['next_expiry']]);
        $this->assertEqualsCanonicalizing(['GLV', 'RGT'], array_keys($this->by($this->misData($this->m['A']['owner'], 'stock', ['days' => 7]), 'sku')), 'a shorter window drops the tubes (20 days away)');
        // branch A2 holds no stock at all: every item is out there
        $a2 = $this->misData($this->m['A']['owner'], 'stock', ['branch_ids' => $this->m['a2']->id]);
        $this->assertSame(['out'], array_values(array_unique($this->rows($a2, 'stock_status'))));
        $this->assertCount(4, $a2['rows']);
    }

    // ---- isolation ------------------------------------------------------------------------------------------------------------------

    public function test_company_b_sees_only_its_own_figures_and_never_a(): void
    {
        $d = $this->misData($this->m['ownerB'], 'revenue-branch');
        $this->assertCount(1, $d['rows']);
        $this->assertSame(['300.00', '300.00'], [$d['totals']['gross'], $d['totals']['collected']]);
        $this->assertSame('300.00', $this->misData($this->m['ownerB'], 'daily-collection')['totals']['collected']);
        $this->assertSame(['HB'], $this->rows($this->misData($this->m['ownerB'], 'revenue-test'), 'code'));
        $this->assertSame([], $this->misData($this->m['ownerB'], 'refunds')['rows']);
        $this->assertSame([], $this->misData($this->m['ownerB'], 'outstanding-dues')['rows']);
        $this->assertSame([], $this->misData($this->m['ownerB'], 'stock')['rows']);

        // asking for a branch of the other company is refused, not silently ignored
        $this->mis($this->m['ownerB'], 'revenue-branch', ['branch_ids' => $this->m['a1']->id])->assertStatus(422)->assertJsonValidationErrors('branch_ids');
        // and B's summary tables hold nothing of A's
        $this->refreshStats($this->m['A']['company']->id);
        $this->refreshStats($this->m['B']['company']->id);
        $this->assertSame('300.00', $this->misData($this->m['ownerB'], 'revenue-branch')['totals']['gross']);
        $this->assertSame('3400.00', $this->misData($this->m['A']['owner'], 'revenue-branch')['totals']['gross']);
    }

    public function test_a_branch_user_only_sees_their_branches(): void
    {
        $acct = $this->m['accountant']; // Accountant at A1 only
        $d = $this->misData($acct, 'revenue-branch');
        $this->assertSame([$this->m['a1']->name], $this->rows($d, 'branch'));
        $this->assertSame(['2000.00', '1800.00'], [$d['totals']['gross'], $d['totals']['collected']]);
        $this->assertSame('1800.00', $this->misData($acct, 'daily-collection')['totals']['collected']);
        $this->assertSame(['Patient Two'], $this->rows($this->misData($acct, 'outstanding-dues'), 'party'), 'ACME is billed at A2');
        $this->assertSame('1300.00', $this->misData($acct, 'daily-collection')['totals']['cash']);

        $this->mis($acct, 'revenue-branch', ['branch_ids' => $this->m['a2']->id])->assertStatus(422);
        $this->assertSame(['A1-0003'], $this->rows($this->misData($acct, 'pending-work'), 'order_no'));
        $this->assertSame(['BC-COL-1'], $this->rows($this->misData($acct, 'pending-samples'), 'barcode'));

        // the same holds for summary data and for the lab-side reports of a receptionist at A2
        $this->refreshStats($this->m['A']['company']->id);
        $this->assertSame(['2000.00'], [$this->misData($acct, 'revenue-branch')['totals']['gross']]);
        $a2 = $this->misData($this->m['recA2'], 'volume-trend');
        $this->assertSame(['2026-12-14', '2026-12-11', '2026-12-10'], $this->rows($a2, 'day'));
        $this->assertSame(['A2-0002'], $this->rows($this->misData($this->m['recA2'], 'pending-work'), 'order_no'));
        $this->mis($this->m['recA2'], 'pending-work', ['branch_ids' => $this->m['a1']->id])->assertStatus(422);
    }

    // ---- export / validation ---------------------------------------------------------------------------------------------------------

    public function test_csv_export_matches_the_screen_and_leaves_an_audit_trail(): void
    {
        $this->flushSession();
        $res = $this->actingAs($this->m['A']['owner'])->get('/mis/daily-collection/export?from=2026-12-10&to=2026-12-16')->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('mis-daily-collection-20261210-20261216.csv', $res->headers->get('Content-Disposition'));
        $csv = $res->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBFDay,Cashier,Cash,Card", $csv);
        $lines = array_map('str_getcsv', array_filter(explode("\n", str_replace("\xEF\xBB\xBF", '', $csv))));
        $total = end($lines);
        $this->assertSame(['Total', '', '1300.00', '200.00', '900.00', '0.00', '300.00', '0.00', '2700.00', '100.00', '2600.00'], $total);
        $this->assertTrue(DB::table('audit_logs')->where('company_id', $this->m['A']['company']->id)->where('event', 'exported')->where('auditable_type', 'mis_report')->exists());
    }

    public function test_csv_neutralises_spreadsheet_formulas_in_names(): void
    {
        $this->asSystem(fn () => DB::table('corporate_clients')->where('id', $this->m['acme'])->update(['name' => '=cmd|calc']));
        $this->flushSession();
        $csv = $this->actingAs($this->m['A']['owner'])->get('/mis/outstanding-dues/export?from=2026-12-10&to=2026-12-16')->streamedContent();
        $this->assertStringContainsString("'=cmd|calc", $csv);
        $this->assertStringNotContainsString(',=cmd', $csv);
    }

    public function test_filters_are_validated(): void
    {
        $owner = $this->m['A']['owner'];
        $this->mis($owner, 'revenue-branch', ['from' => 'yesterday'])->assertStatus(422);
        $this->mis($owner, 'revenue-branch', ['from' => '2024-01-01', 'to' => '2026-12-16'])->assertStatus(422)->assertJsonValidationErrors('from');
        $this->mis($owner, 'revenue-branch', ['department_id' => 'not-a-uuid'])->assertStatus(422);
        $this->mis($owner, 'stock', ['days' => 9999])->assertStatus(422);
        // reversed dates are swapped, not an error
        $this->assertSame('3400.00', $this->misData($owner, 'revenue-branch', ['from' => '2026-12-16', 'to' => '2026-12-10'])['totals']['gross']);
    }

    public function test_row_cap_marks_the_result_as_truncated_and_totals_stay_true(): void
    {
        $svc = app(MisReportService::class);
        $f = $svc->filters($this->m['A']['owner'], $this->m['A']['company']->id, ['from' => '2026-12-10', 'to' => '2026-12-16']);
        $res = $svc->run('revenue-test', $f, 2);
        $this->assertTrue($res['truncated']);
        $this->assertCount(2, $res['rows']);
        $this->assertSame(['items' => 8, 'revenue' => '3350.00', 'avg_price' => null], $res['totals'], 'totals cover every test, not just the rows shown');
    }
}
