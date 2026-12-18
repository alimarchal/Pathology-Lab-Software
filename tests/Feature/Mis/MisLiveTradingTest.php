<?php

namespace Tests\Feature\Mis;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/**
 * MIS figures against money that really moved through the counter (orders, payments, approved refunds and discounts, cancelled lines) and checked against
 * the other reports and the database. Three branches: MAIN, EAST, WEST. Every sale is one HB 300 + GLU 200 order = 500, unless said otherwise.
 */
class MisLiveTradingTest extends TestCase
{
    use BuildsLabFixtures, BuildsSplitFixtures, RefreshDatabase;

    private array $lab;

    private $east;

    private $west;

    private array $rec = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab('Mis Live Lab');
        $this->asSystem(fn () => DB::table('companies')->where('id', $this->lab['company']->id)->update(['timezone' => 'Asia/Karachi']));
        $this->east = $this->secondBranch($this->lab, 'EAST');
        $this->west = $this->secondBranch($this->lab, 'WEST');
        $this->lab['accountant'] = $this->staff($this->lab, 'Accountant');
        $this->rec = ['main' => $this->lab['reception'], 'east' => $this->staff($this->lab, 'Receptionist', $this->east), 'west' => $this->staff($this->lab, 'Receptionist', $this->west)];
        foreach (['east' => $this->east, 'west' => $this->west, 'main' => $this->lab['branch']] as $k => $branch) {
            $this->asSystem(fn () => $this->ins('cashier_shifts', ['company_id' => $this->lab['company']->id, 'branch_id' => $branch->id, 'user_id' => $this->rec[$k]->id, 'status' => 'open', 'opened_at' => now()->subDay(), 'opening_cash' => 0]));
        }
        // a person who works at MAIN and EAST only, with the right to read reports
        $this->lab['two'] = $this->staff($this->lab, 'Accountant');
        $this->asSystem(fn () => $this->lab['two']->grantBranches([$this->east->id]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $utc): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse($utc, 'UTC'));
    }

    private function sell(string $branch, array $over = []): array
    {
        $r = $this->as($this->rec[$branch])->postJson('/lab/orders', $over + [
            'patient_id' => $this->patient($this->lab)->id, 'collect_now' => true,
            'items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['glu']->id]],
        ]);
        $this->assertSame(201, $r->status(), $r->getContent());

        return $r->json('data');
    }

    private function mis(string $key, array $q = [], ?object $as = null): array
    {
        return $this->as($as ?? $this->lab['owner'])->getJson("/mis/{$key}/data?".http_build_query($q + ['from' => '2026-12-14', 'to' => '2026-12-18']))->assertOk()->json('data');
    }

    private function approve(string $kind, string $subject, array $payload, string $maker = 'main'): void
    {
        $id = $this->as($this->rec[$maker])->postJson('/lab/approvals', ['kind' => $kind, 'subject_id' => $subject, 'reason' => 'agreed with the patient', 'payload' => $payload])->assertCreated()->json('data.id');
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/approve")->assertOk();
    }

    private function paymentId(string $invoice): string
    {
        return $this->asSystem(fn () => DB::table('payments')->where('invoice_id', $invoice)->value('id'));
    }

    public function test_a_refund_is_counted_on_the_day_it_was_given_and_a_discount_lowers_net_but_not_gross(): void
    {
        $this->at('2026-12-15 08:00:00');
        $a = $this->sell('main', ['payments' => [['method' => 'card', 'amount' => 500]]]);
        $b = $this->sell('main', ['payments' => [['method' => 'cash', 'amount' => 100]]]);

        $this->at('2026-12-17 08:00:00');
        $this->approve('refund', $this->paymentId($a['invoice']['id']), ['amount' => 120, 'method' => 'card']);
        $this->approve('discount', $b['invoice']['id'], ['mode' => 'amount', 'value' => 50]);

        $day = collect($this->mis('daily-collection')['rows'])->keyBy('day');
        $this->assertSame(['600.00', '0.00'], [$day['2026-12-15']['collected'], $day['2026-12-15']['refunded']], 'the money came in on the 15th');
        $this->assertSame(['0.00', '120.00', '-120.00'], [$day['2026-12-17']['collected'], $day['2026-12-17']['refunded'], $day['2026-12-17']['net']], 'the refund is shown on the 17th');

        $rev = $this->mis('revenue-branch');
        $this->assertSame(['1000.00', '50.00', '950.00', '600.00', '120.00'], array_map(fn ($k) => $rev['totals'][$k], ['gross', 'discount', 'net', 'collected', 'refunded']));
        $this->assertSame(['480.00'], [$this->mis('daily-collection')['totals']['net']], '600 in, 120 out');
    }

    public function test_cancelling_a_test_after_the_sale_takes_it_out_of_revenue_and_the_test_ranking(): void
    {
        $this->at('2026-12-15 08:00:00');
        $a = $this->sell('main');
        $item = $this->asSystem(fn () => DB::table('order_items')->where('order_id', $a['order']['id'])->where('test_id', $this->lab['glu']->id)->value('id'));

        $before = $this->mis('revenue-test');
        $this->assertSame('500.00', $before['totals']['revenue']);

        $this->as($this->lab['reception'])->postJson("/lab/orders/{$a['order']['id']}/items/{$item}/cancel", ['reason' => 'patient declined'])->assertOk();

        $after = $this->mis('revenue-test');
        $this->assertSame(['HB'], array_column($after['rows'], 'code'));
        $this->assertSame('300.00', $after['totals']['revenue']);
        $this->assertSame('300.00', $this->mis('revenue-branch')['totals']['net'], 'the invoice shrank with the order');
    }

    public function test_a_sale_after_midnight_in_the_labs_timezone_is_on_that_local_day_in_every_money_report(): void
    {
        // 22:30 UTC on the 16th = 03:30 on the 17th in Karachi
        $this->at('2026-12-16 22:30:00');
        $this->sell('main', ['payments' => [['method' => 'cash', 'amount' => 500]]]);

        $rows = collect($this->mis('daily-collection')['rows'])->keyBy('day');
        $this->assertArrayNotHasKey('2026-12-16', $rows->all());
        $this->assertSame('500.00', $rows['2026-12-17']['collected']);
        $this->assertSame('500.00', $this->mis('daily-collection', ['from' => '2026-12-17', 'to' => '2026-12-17'])['totals']['collected']);
        $this->assertSame('0.00', $this->mis('daily-collection', ['from' => '2026-12-16', 'to' => '2026-12-16'])['totals']['collected'] ?? '0.00');
        $this->assertSame('500.00', $this->mis('revenue-branch', ['from' => '2026-12-17', 'to' => '2026-12-17'])['totals']['gross']);
    }

    public function test_a_user_of_two_branches_sees_exactly_those_two_and_cannot_pick_the_third(): void
    {
        $this->at('2026-12-16 08:00:00');
        $this->sell('main', ['payments' => [['method' => 'cash', 'amount' => 500]]]);
        $this->sell('east', ['payments' => [['method' => 'cash', 'amount' => 300]]]);
        $this->sell('west', ['payments' => [['method' => 'cash', 'amount' => 200]]]);
        $two = $this->lab['two'];

        $rev = $this->mis('revenue-branch', [], $two);
        $this->assertEqualsCanonicalizing([$this->lab['branch']->name, $this->east->name], array_column($rev['rows'], 'branch'));
        $this->assertSame(['1000.00', '800.00'], [$rev['totals']['gross'], $rev['totals']['collected']], 'WEST (500 billed, 200 paid) is not in the totals');

        $this->assertSame('300.00', $this->mis('daily-collection', ['branch_ids' => $this->east->id], $two)['totals']['collected']);
        $this->as($two)->getJson('/mis/daily-collection/data?from=2026-12-14&to=2026-12-18&branch_ids='.$this->west->id)->assertStatus(422)->assertJsonValidationErrors('branch_ids');
        // a mix of allowed and not allowed ids quietly keeps only the allowed one, it never widens the view
        $mix = $this->mis('daily-collection', ['branch_ids' => $this->east->id.','.$this->west->id], $two);
        $this->assertSame('300.00', $mix['totals']['collected']);

        $owner = $this->mis('revenue-branch');
        $this->assertCount(3, $owner['rows']);
        $this->assertSame('1500.00', $owner['totals']['gross']);
    }

    public function test_branch_filters_add_up_to_the_company_figure(): void
    {
        $this->at('2026-12-16 08:00:00');
        $this->sell('main', ['payments' => [['method' => 'cash', 'amount' => 500]]]);
        $this->sell('main', ['payments' => [['method' => 'card', 'amount' => 250]]]);
        $this->sell('east', ['payments' => [['method' => 'wallet', 'amount' => 125.50]]]);
        $this->sell('west');

        $all = $this->mis('daily-collection')['totals'];
        $parts = array_map(fn ($b) => $this->mis('daily-collection', ['branch_ids' => $b->id])['totals'], [$this->lab['branch'], $this->east, $this->west]);

        foreach (['cash', 'card', 'wallet', 'collected', 'net'] as $col) {
            $this->assertEqualsWithDelta((float) $all[$col], array_sum(array_map(fn ($p) => (float) $p[$col], $parts)), 0.001, "{$col}: branches add up to the company");
        }
        $this->assertSame('875.50', $all['collected']);
        $this->assertSame('0.00', $parts[2]['collected']);
    }

    public function test_money_reports_agree_with_each_other_and_with_the_day_close_sheet(): void
    {
        $this->at('2026-12-16 08:00:00');
        $a = $this->sell('main', ['payments' => [['method' => 'card', 'amount' => 400], ['method' => 'cash', 'amount' => 100]]]);
        $this->approve('refund', $this->paymentId($a['invoice']['id']), ['amount' => 40, 'method' => 'card']);

        $session = ['current_branch_id' => $this->lab['branch']->id];
        $close = $this->as($this->lab['manager'])->withSession($session)->getJson('/lab/day-close?date=2026-12-16')->assertOk()->json('data');
        $mis = $this->mis('daily-collection', ['from' => '2026-12-16', 'to' => '2026-12-16', 'branch_ids' => $this->lab['branch']->id])['totals'];

        $this->assertSame($close['net_collection'], $mis['net']);
        $this->assertSame($close['net_cash'], number_format((float) $mis['cash'], 2, '.', ''));
        $this->assertSame($close['invoices']['net'], $this->mis('revenue-branch', ['from' => '2026-12-16', 'to' => '2026-12-16', 'branch_ids' => $this->lab['branch']->id])['totals']['net']);
        $this->assertSame($close['refunds_by_method']['card']['total'], $this->mis('refunds')['totals']['amount']);
    }

    public function test_a_voided_invoice_leaves_revenue_and_outstanding_dues(): void
    {
        $this->at('2026-12-16 08:00:00');
        $keep = $this->sell('main', ['payments' => [['method' => 'cash', 'amount' => 200]]]);
        $void = $this->sell('main');
        $this->asSystem(fn () => DB::table('invoices')->where('id', $void['invoice']['id'])->update(['status' => 'void', 'voided_at' => now()]));

        $this->assertSame('500.00', $this->mis('revenue-branch')['totals']['gross']);
        $dues = $this->mis('outstanding-dues');
        $this->assertSame('300.00', $dues['totals']['balance'], 'only the part-paid invoice is owed');
        $this->assertNotEmpty($keep);
    }

    public function test_paying_the_balance_clears_the_patient_from_outstanding_dues(): void
    {
        $this->at('2026-12-16 08:00:00');
        $a = $this->sell('main', ['payments' => [['method' => 'cash', 'amount' => 100]]]);
        $this->assertSame('400.00', $this->mis('outstanding-dues')['totals']['balance']);

        $this->as($this->lab['reception'])->postJson("/lab/invoices/{$a['invoice']['id']}/payments", ['method' => 'cash', 'amount' => 400])->assertCreated();
        $dues = $this->mis('outstanding-dues');
        $this->assertSame([], $dues['rows']);
        $this->assertSame('500.00', $this->mis('daily-collection')['totals']['collected']);
    }

    public function test_staff_without_report_rights_get_nothing_from_the_money_endpoints(): void
    {
        $this->at('2026-12-16 08:00:00');
        $this->sell('main', ['payments' => [['method' => 'cash', 'amount' => 500]]]);

        foreach (['revenue-branch', 'daily-collection', 'refunds', 'outstanding-dues', 'discounts'] as $key) {
            $this->as($this->lab['reception'])->getJson("/mis/{$key}/data?from=2026-12-14&to=2026-12-18")->assertForbidden();
            $this->as($this->lab['tech'])->getJson("/mis/{$key}/data?from=2026-12-14&to=2026-12-18")->assertForbidden();
        }
        $this->assertSame('500.00', $this->mis('daily-collection', [], $this->lab['accountant'])['totals']['collected']);
    }
}
