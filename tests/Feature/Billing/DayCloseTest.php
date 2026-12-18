<?php

namespace Tests\Feature\Billing;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/**
 * The day-close sheet on money that really moved through the counter (orders, payments, approved refunds and discounts), at two branches and on two days.
 *
 *  17 Dec, MAIN (Receptionist R1, 10:00 UTC):  order A 500, card 300 + cash 200 paid, refund 100 card (approved), discount 25 approved on order B
 *                                               order B 500, discount 25 -> 475, cash 100 paid, 375 outstanding
 *  17 Dec, EAST (Receptionist R2):               order C 500, cash 500 paid
 *  18 Dec, MAIN:                                 order D 500, cash 500 paid
 */
class DayCloseTest extends TestCase
{
    use BuildsLabFixtures, BuildsSplitFixtures, RefreshDatabase;

    private array $lab;

    private $east;

    private $r2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab('Day Close Lab');
        $this->east = $this->secondBranch($this->lab);
        $this->asSystem(fn () => $this->lab['owner']->grantBranches([$this->east->id]));
        $this->r2 = $this->staff($this->lab, 'Receptionist', $this->east);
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

    private function sell(object $rec, array $branchLab, array $over = []): array
    {
        $this->openShiftIfNone($branchLab, $rec);
        $r = $this->as($rec)->postJson('/lab/orders', $over + [
            'patient_id' => $this->patient($branchLab)->id,
            'items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['glu']->id]],
        ]);
        $this->assertSame(201, $r->status(), $r->getContent());

        return $r->json('data');
    }

    private function openShiftIfNone(array $branchLab, object $user): void
    {
        $has = $this->asSystem(fn () => DB::table('cashier_shifts')->where('user_id', $user->id)->where('status', 'open')->exists());
        $has || $this->asSystem(fn () => $this->ins('cashier_shifts', ['company_id' => $this->lab['company']->id, 'branch_id' => $branchLab['branch']->id, 'user_id' => $user->id, 'status' => 'open', 'opened_at' => now(), 'opening_cash' => 0]));
    }

    private function eastLab(): array
    {
        return ['branch' => $this->east] + $this->lab;
    }

    private function trade(): void
    {
        $this->at('2026-12-17 10:00:00');
        $a = $this->sell($this->lab['reception'], $this->lab, ['payments' => [['method' => 'card', 'amount' => 300], ['method' => 'cash', 'amount' => 200]]]);
        $payment = $this->asSystem(fn () => DB::table('payments')->where('invoice_id', $a['invoice']['id'])->where('method', 'card')->value('id'));
        $req = $this->as($this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'refund', 'subject_id' => $payment, 'reason' => 'test cancelled', 'payload' => ['amount' => 100, 'method' => 'card']])->assertCreated()->json('data.id');
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$req}/approve")->assertOk();

        $b = $this->sell($this->lab['reception'], $this->lab, ['payments' => [['method' => 'cash', 'amount' => 100]]]);
        $d = $this->as($this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'discount', 'subject_id' => $b['invoice']['id'], 'reason' => 'regular patient', 'payload' => ['mode' => 'amount', 'value' => 25]])->assertCreated()->json('data.id');
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$d}/approve")->assertOk();

        $this->sell($this->r2, $this->eastLab(), ['payments' => [['method' => 'cash', 'amount' => 500]]]);

        $this->at('2026-12-18 10:00:00');
        $this->sell($this->lab['reception'], $this->lab, ['payments' => [['method' => 'cash', 'amount' => 500]]]);
    }

    private function close(string $date, ?string $branch = 'main', ?object $as = null): array
    {
        $session = ['current_branch_id' => $branch === 'main' ? $this->lab['branch']->id : ($branch === 'east' ? $this->east->id : null)];

        return $this->as($as ?? $this->lab['owner'])->withSession($session)->getJson('/lab/day-close?date='.$date)->assertOk()->json('data');
    }

    public function test_one_branch_one_day_adds_up_collections_refunds_discounts_and_outstanding(): void
    {
        $this->trade();
        $d = $this->close('2026-12-17');

        $this->assertSame('2026-12-17', $d['date']);
        $this->assertSame(['count' => 2, 'total' => '300.00'], $d['collections_by_method']['cash'] ?? null);
        $this->assertSame(['count' => 1, 'total' => '300.00'], $d['collections_by_method']['card']);
        $this->assertSame(['count' => 1, 'total' => '100.00'], $d['refunds_by_method']['card']);
        $this->assertSame('500.00', $d['net_collection'], '600 cash and card in, 100 refunded');
        $this->assertSame('300.00', $d['net_cash']);
        $this->assertSame(['count' => 2, 'gross' => '1000.00', 'discounts' => '25.00', 'net' => '975.00', 'outstanding' => '475.00'], $d['invoices']);
        $this->assertSame(0, $d['waivers']['count']);
    }

    public function test_a_day_with_no_trading_is_all_zeros_and_the_next_day_holds_only_its_own_sale(): void
    {
        $this->trade();

        $empty = $this->close('2026-12-16');
        $this->assertSame([], $empty['collections_by_method']);
        $this->assertSame('0.00', $empty['net_collection']);
        $this->assertSame(0, $empty['invoices']['count']);

        $next = $this->close('2026-12-18');
        $this->assertSame('500.00', $next['net_collection']);
        $this->assertSame(1, $next['invoices']['count']);
        $this->assertSame([], $next['refunds_by_method']);
    }

    public function test_branches_never_leak_into_each_other_and_all_branches_is_the_exact_sum(): void
    {
        $this->trade();

        $east = $this->close('2026-12-17', 'east');
        $this->assertSame('500.00', $east['net_collection']);
        $this->assertSame(1, $east['invoices']['count']);
        $this->assertSame([], $east['refunds_by_method'], 'the refund belongs to MAIN');

        $all = $this->close('2026-12-17', null);
        $this->assertSame('1000.00', $all['net_collection'], '500 MAIN + 500 EAST');
        $this->assertSame('800.00', $all['net_cash']);
        $this->assertSame(3, $all['invoices']['count']);
        $this->assertSame(null, $all['branch_id']);
    }

    public function test_a_voided_payment_and_another_company_do_not_count(): void
    {
        $this->trade();
        $rival = $this->createLab('Rival Day Lab');
        $rivalLab = $rival + $this->catalog($rival) + ['reception' => $this->staff($rival, 'Receptionist')];
        $this->at('2026-12-17 11:00:00');
        $this->asSystem(fn () => $this->ins('cashier_shifts', ['company_id' => $rival['company']->id, 'branch_id' => $rival['branch']->id, 'user_id' => $rivalLab['reception']->id, 'status' => 'open', 'opened_at' => now(), 'opening_cash' => 0]));
        $this->as($rivalLab['reception'])->postJson('/lab/orders', ['patient_id' => $this->patient($rivalLab)->id, 'items' => [['type' => 'test', 'id' => $rivalLab['lip']->id]], 'payments' => [['method' => 'cash', 'amount' => 900]]])->assertCreated();

        $cash = $this->asSystem(fn () => DB::table('payments')->where('company_id', $this->lab['company']->id)->where('method', 'cash')->orderBy('received_at')->first());
        $this->asSystem(fn () => DB::table('payments')->where('id', $cash->id)->update(['status' => 'void', 'voided_at' => now(), 'voided_by' => $this->lab['owner']->id, 'void_reason' => 'keyed twice']));

        $d = $this->close('2026-12-17', null);
        $this->assertSame('1000.00', $d['net_collection'] === '' ? '' : number_format((float) $d['net_collection'] + (float) $cash->amount, 2, '.', ''), 'only the voided cash is gone; nothing of the rival lab is added');
        $this->assertArrayNotHasKey('900.00', array_column($d['collections_by_method'], 'total'));
    }

    public function test_only_staff_who_may_see_every_cashier_can_open_the_sheet_and_the_date_is_validated(): void
    {
        $this->trade();
        $this->as($this->lab['reception'])->getJson('/lab/day-close?date=2026-12-17')->assertForbidden();
        $this->as($this->lab['tech'])->getJson('/lab/day-close?date=2026-12-17')->assertForbidden();
        $this->as($this->lab['manager'])->getJson('/lab/day-close?date=not-a-date')->assertStatus(422);
        $this->as($this->lab['manager'])->getJson('/lab/day-close?date=2026-12-17')->assertOk();
    }

    public function test_the_sheet_lists_the_shifts_of_the_day_and_flags_the_ones_still_open(): void
    {
        $this->trade();
        $d = $this->close('2026-12-17');
        $this->assertSame(1, $d['open_shifts']);
        $this->assertCount(1, $d['shifts']);

        $this->at('2026-12-17 20:00:00');
        $shift = $d['shifts'][0]['id'];
        $this->as($this->lab['reception'])->postJson("/lab/shifts/{$shift}/close", ['counted_cash' => 800])->assertOk();
        $after = $this->close('2026-12-17');
        $this->assertSame(0, $after['open_shifts']);
        $this->assertSame('closed', $after['shifts'][0]['status']);
        $this->assertSame('0.00', $after['shifts'][0]['variance'], 'counted 800 = 200 + 100 + 500 cash taken in the shift');
    }

    public function test_a_payment_after_midnight_in_the_labs_own_timezone_belongs_to_that_local_day(): void
    {
        // Lab in Karachi (UTC+5): 03:30 on 18 Dec local is 22:30 on 17 Dec UTC
        $this->asSystem(fn () => DB::table('companies')->where('id', $this->lab['company']->id)->update(['timezone' => 'Asia/Karachi']));
        $this->at('2026-12-17 22:30:00');
        $this->sell($this->lab['reception'], $this->lab, ['payments' => [['method' => 'cash', 'amount' => 500]]]);

        $local17 = $this->close('2026-12-17');
        $local18 = $this->close('2026-12-18');

        $this->assertSame('0.00', $local17['net_collection'], 'at 03:30 on the 18th it is not the 17th for this lab');
        $this->assertSame('500.00', $local18['net_collection'], 'the night-shift sale is on the day sheet of the 18th');
    }
}
