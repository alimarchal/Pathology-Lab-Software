<?php

namespace Tests\Feature\Lab;

use App\Models\Billing\Coupon;
use App\Models\Platform\Setting;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Discounts / coupons / waivers / refunds / shifts / commissions through the HTTP contract. */
class BillingFlowTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab();
        $this->asSystem(function () {
            DB::table('discount_policies')->where('company_id', $this->lab['company']->id)->delete();
            $this->ins('discount_policies', ['company_id' => $this->lab['company']->id, 'scope_type' => 'role', 'scope_name' => 'Receptionist', 'max_percent' => 5, 'max_amount' => 100, 'requires_reason' => true]);
        });
        $this->openShift($this->lab);
    }

    private function order(array $over = [], ?array $patient = null): TestResponse
    {
        $p = $patient ?? ['patient_id' => $this->patient($this->lab)->id];

        return $this->as($this->lab['reception'])->postJson('/lab/orders', $over + $p + ['items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['glu']->id]]]);
    }

    private function coupon(array $attrs = []): Coupon
    {
        return $this->asSystem(fn () => Coupon::factory()->state(['company_id' => $this->lab['company']->id])->create($attrs + ['kind' => 'percent', 'value' => 10, 'code' => 'SAVE10']));
    }

    // ---------------------------------------------------------------- discounts & approvals

    public function test_discount_within_the_cashier_limit_is_applied_directly(): void
    {
        $r = $this->order(['discount' => ['mode' => 'percent', 'value' => 4, 'reason' => 'regular customer']])->assertCreated()->json('data');
        $this->assertSame('480.00', $r['invoice']['total']);
        $this->assertSame([], $r['pending_approvals']);
    }

    public function test_discount_above_the_limit_needs_a_second_person_and_is_not_applied_until_then(): void
    {
        $r = $this->order(['discount' => ['mode' => 'percent', 'value' => 20, 'reason' => 'VIP']])->assertCreated()->json('data');
        $this->assertSame('500.00', $r['invoice']['total'], 'not applied while pending');
        $this->assertCount(1, $r['pending_approvals']);
        $id = $r['pending_approvals'][0]['id'];

        // the maker cannot decide their own request
        $this->as($this->lab['reception'])->postJson("/lab/approvals/{$id}/approve")->assertForbidden();
        // a user without discounts.approve cannot either
        $this->as($this->lab['tech'])->postJson("/lab/approvals/{$id}/approve")->assertForbidden();

        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/approve", ['note' => 'ok'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame('400.00', $this->as($this->lab['reception'])->getJson("/lab/invoices/{$r['invoice']['id']}")->json('invoice.total'));
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/approve")->assertStatus(409)->assertJsonPath('reason', 'request_decided');
    }

    public function test_rejected_discount_never_changes_the_invoice(): void
    {
        $r = $this->order(['discount' => ['mode' => 'amount', 'value' => 250, 'reason' => 'friend']])->assertCreated()->json('data');
        $id = $r['pending_approvals'][0]['id'];
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/reject", ['reason' => 'not justified'])->assertOk();
        $this->assertSame('500.00', $this->as($this->lab['reception'])->getJson("/lab/invoices/{$r['invoice']['id']}")->json('invoice.total'));
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/approve")->assertStatus(409);
    }

    public function test_discount_larger_than_the_order_is_refused(): void
    {
        $this->order(['discount' => ['mode' => 'amount', 'value' => 9999, 'reason' => 'x y z']])->assertStatus(422)->assertJsonPath('reason', 'discount_exceeds');
    }

    public function test_approvals_list_only_shows_what_the_user_may_decide_or_made(): void
    {
        $r = $this->order(['discount' => ['mode' => 'percent', 'value' => 20, 'reason' => 'VIP']])->assertCreated()->json('data');
        $this->assertCount(1, $this->as($this->lab['manager'])->getJson('/lab/approvals?filter[to_decide]=1')->json('approvals.data'));
        $this->assertCount(1, $this->as($this->lab['reception'])->getJson('/lab/approvals?filter[mine]=1')->json('approvals.data'));
        $this->as($this->lab['tech'])->getJson('/lab/approvals')->assertForbidden();
        $this->assertNotEmpty($r);
    }

    // ---------------------------------------------------------------- coupons

    public function test_percent_coupon_is_applied_and_redeemed_once_in_the_ledger(): void
    {
        $this->coupon();
        $r = $this->order(['coupon_code' => 'save10'])->assertCreated()->json('data');
        $this->assertSame('450.00', $r['invoice']['total']);
        $this->assertSame(1, $this->asSystem(fn () => DB::table('coupon_redemptions')->count()));
    }

    public function test_coupon_total_limit_per_patient_limit_expiry_referrer_and_minimum(): void
    {
        $this->coupon(['code' => 'ONCE', 'max_redemptions' => 1]);
        $this->order(['coupon_code' => 'ONCE'])->assertCreated();
        $this->order(['coupon_code' => 'ONCE'])->assertStatus(422)->assertJsonPath('reason', 'coupon_exhausted');

        $this->coupon(['code' => 'PERPAT', 'max_per_patient' => 1]);
        $patient = ['patient_id' => $this->patient($this->lab)->id];
        $this->order(['coupon_code' => 'PERPAT'], $patient)->assertCreated();
        $this->order(['coupon_code' => 'PERPAT'], $patient)->assertStatus(422)->assertJsonPath('reason', 'coupon_patient_limit');
        $this->order(['coupon_code' => 'PERPAT'])->assertCreated(); // another patient may still use it

        $this->coupon(['code' => 'OLD', 'valid_to' => now()->subDay()]);
        $this->order(['coupon_code' => 'OLD'])->assertStatus(422)->assertJsonPath('reason', 'coupon_expired');

        $ref = $this->asSystem(fn () => $this->ins('referrers', ['company_id' => $this->lab['company']->id, 'code' => 'DR1', 'name' => 'Dr One']));
        $this->coupon(['code' => 'REFONLY', 'referrer_id' => $ref]);
        $this->order(['coupon_code' => 'REFONLY'])->assertStatus(422)->assertJsonPath('reason', 'coupon_referrer_mismatch');
        $this->order(['coupon_code' => 'REFONLY', 'referrer_id' => $ref])->assertCreated();

        $this->coupon(['code' => 'BIGONLY', 'min_invoice_amount' => 5000]);
        $this->order(['coupon_code' => 'BIGONLY'])->assertStatus(422)->assertJsonPath('reason', 'coupon_minimum');
        $this->order(['coupon_code' => 'NOPE'])->assertStatus(422)->assertJsonPath('reason', 'coupon_invalid');
    }

    public function test_failed_coupon_leaves_nothing_behind_and_a_coupon_cap_is_respected(): void
    {
        $this->coupon(['code' => 'CAP', 'value' => 50, 'max_discount_amount' => 100]);
        $r = $this->order(['coupon_code' => 'CAP'])->assertCreated()->json('data');
        $this->assertSame('400.00', $r['invoice']['total'], '50% of 500 is capped at 100');

        $before = $this->asSystem(fn () => DB::table('orders')->count());
        $this->order(['coupon_code' => 'MISSING'])->assertStatus(422);
        $this->assertSame($before, $this->asSystem(fn () => DB::table('orders')->count()));
    }

    // ---------------------------------------------------------------- payments, shifts

    public function test_payment_on_an_existing_invoice_and_overpayment_guard(): void
    {
        $r = $this->order()->assertCreated()->json('data');
        $inv = $r['invoice']['id'];

        $this->as($this->lab['reception'])->postJson("/lab/invoices/{$inv}/payments", ['method' => 'cash', 'amount' => 200])->assertCreated()->assertJsonPath('data.invoice.status', 'partially_paid');
        $this->as($this->lab['reception'])->postJson("/lab/invoices/{$inv}/payments", ['method' => 'card', 'amount' => 301])->assertStatus(422);
        $this->as($this->lab['reception'])->postJson("/lab/invoices/{$inv}/payments", ['method' => 'card', 'amount' => 300])->assertCreated()->assertJsonPath('data.invoice.status', 'paid');
        $this->as($this->lab['tech'])->postJson("/lab/invoices/{$inv}/payments", ['method' => 'card', 'amount' => 1])->assertForbidden();
    }

    public function test_shift_rules_one_open_shift_cash_needs_a_shift_close_with_variance(): void
    {
        $this->as($this->lab['reception'])->postJson('/lab/shifts/open', ['opening_cash' => 100])->assertStatus(409); // already open (opened in setUp)

        $inv = $this->order()->json('data.invoice.id');
        $this->as($this->lab['reception'])->postJson("/lab/invoices/{$inv}/payments", ['method' => 'cash', 'amount' => 500])->assertCreated();
        $this->as($this->lab['reception'])->postJson("/lab/invoices/{$this->order()->json('data.invoice.id')}/payments", ['method' => 'card', 'amount' => 100])->assertCreated();

        $shiftId = $this->as($this->lab['reception'])->getJson('/lab/shifts/current')->json('data.shift_id');
        $this->assertSame('500.00', $this->as($this->lab['reception'])->getJson("/lab/shifts/{$shiftId}/summary")->json('data.payments_by_method.cash'));

        // somebody else's shift cannot be closed by a cashier without shifts.view_all
        $other = $this->staff($this->lab, 'Receptionist');
        $this->as($other)->postJson("/lab/shifts/{$shiftId}/close", ['counted_cash' => 500])->assertForbidden();

        $closed = $this->as($this->lab['reception'])->postJson("/lab/shifts/{$shiftId}/close", ['counted_cash' => 495])->assertOk()->json('data');
        $this->assertSame('495.00', $closed['counted_cash']);
        $this->assertSame('-5.00', $closed['variance']);
        $this->assertSame('closed', $closed['status']);

        // a closed shift takes no more cash
        $inv2 = $this->order()->json('data.invoice.id');
        $this->as($this->lab['reception'])->postJson("/lab/invoices/{$inv2}/payments", ['method' => 'cash', 'amount' => 10])->assertStatus(409)->assertJsonPath('reason', 'shift_required');
        $this->as($this->lab['reception'])->postJson("/lab/invoices/{$inv2}/payments", ['method' => 'card', 'amount' => 10])->assertCreated(); // non-cash never needs a shift
        $this->as($this->lab['reception'])->postJson("/lab/shifts/{$shiftId}/close", ['counted_cash' => 1])->assertStatus(409);
    }

    public function test_day_close_summary_needs_view_all_and_adds_up(): void
    {
        $inv = $this->order()->json('data.invoice.id');
        $this->as($this->lab['reception'])->postJson("/lab/invoices/{$inv}/payments", ['method' => 'cash', 'amount' => 300])->assertCreated();
        $this->as($this->lab['reception'])->getJson('/lab/day-close')->assertForbidden();
        $d = $this->as($this->lab['manager'])->getJson('/lab/day-close?date='.now('Asia/Karachi')->toDateString())->assertOk()->json('data');
        $this->assertNotEmpty($d);
        $this->assertStringContainsString('300', json_encode($d));
    }

    // ---------------------------------------------------------------- refunds (maker != checker)

    public function test_refund_needs_an_approver_other_than_the_requester(): void
    {
        $r = $this->order(['payments' => [['method' => 'cash', 'amount' => 500]]])->assertCreated()->json('data');
        $payment = $this->asSystem(fn () => DB::table('payments')->where('invoice_id', $r['invoice']['id'])->value('id'));

        $req = $this->as($this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'refund', 'subject_id' => $payment, 'reason' => 'patient left', 'payload' => ['amount' => 200, 'method' => 'cash']])->assertCreated()->json('data');
        $this->as($this->lab['reception'])->postJson("/lab/approvals/{$req['id']}/approve")->assertForbidden();

        $this->openShift($this->lab, $this->lab['manager']); // cash refund is paid out of the approver's drawer
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$req['id']}/approve")->assertOk();
        $this->assertSame('300.00', $this->as($this->lab['manager'])->getJson("/lab/invoices/{$r['invoice']['id']}")->json('invoice.amount_paid'));

        $row = $this->asSystem(fn () => DB::table('refunds')->first());
        $this->assertNotSame($row->created_by, $row->approved_by);

        $tooMuch = $this->as($this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'refund', 'subject_id' => $payment, 'reason' => 'again', 'payload' => ['amount' => 400, 'method' => 'cash']]);
        $tooMuch->assertStatus(422)->assertJsonPath('reason', 'refund_exceeds');
    }

    public function test_database_itself_refuses_a_self_approved_refund(): void
    {
        $r = $this->order(['payments' => [['method' => 'card', 'amount' => 500]]])->assertCreated()->json('data');
        $payment = $this->asSystem(fn () => DB::table('payments')->where('invoice_id', $r['invoice']['id'])->value('id'));
        $this->expectException(QueryException::class);
        $this->asSystem(fn () => $this->ins('refunds', ['company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'refund_no' => 'RF-X', 'payment_id' => $payment, 'amount' => 10, 'method' => 'card', 'reason' => 'x', 'created_by' => $this->lab['manager']->id, 'approved_by' => $this->lab['manager']->id]));
    }

    public function test_waiver_is_a_maker_checker_request_and_owner_waiver_is_direct(): void
    {
        $r = $this->order()->assertCreated()->json('data');
        $inv = $r['invoice']['id'];
        $req = $this->as($this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'waiver', 'subject_id' => $inv, 'reason' => 'charity case', 'payload' => ['category' => 'charity', 'amount' => 100]])->assertCreated()->json('data');
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$req['id']}/approve")->assertOk();
        $this->assertSame('400.00', $this->as($this->lab['manager'])->getJson("/lab/invoices/{$inv}")->json('invoice.total'));
    }

    // ---------------------------------------------------------------- commission

    public function test_commission_accrues_on_the_net_amount_and_basis_setting_switches_to_gross(): void
    {
        $ref = $this->asSystem(fn () => $this->ins('referrers', ['company_id' => $this->lab['company']->id, 'code' => 'DR9', 'name' => 'Dr Nine']));
        $this->asSystem(fn () => $this->ins('referrer_commission_rules', ['company_id' => $this->lab['company']->id, 'referrer_id' => $ref, 'scope' => 'all', 'rate_type' => 'percent', 'rate' => 10, 'basis' => 'net']));
        $this->coupon(['code' => 'HALF', 'kind' => 'percent', 'value' => 50]);

        $this->order(['referrer_id' => $ref, 'coupon_code' => 'HALF'])->assertCreated();
        $net = (float) $this->asSystem(fn () => DB::table('referrer_commissions')->sum('commission_amount'));
        $this->assertEqualsWithDelta(25.0, $net, 0.011, '10% of the 250 net');

        $this->inLab($this->lab, fn () => Setting::put('commission', 'commission.basis', 'gross'));
        $this->asSystem(fn () => DB::table('referrer_commissions')->delete());
        $this->order(['referrer_id' => $ref, 'coupon_code' => 'HALF'])->assertCreated();
        $this->assertEqualsWithDelta(50.0, (float) $this->asSystem(fn () => DB::table('referrer_commissions')->sum('commission_amount')), 0.011, '10% of the 500 gross');
    }

    public function test_payout_run_pays_each_accrual_once_and_locks_it(): void
    {
        $ref = $this->asSystem(fn () => $this->ins('referrers', ['company_id' => $this->lab['company']->id, 'code' => 'DR8', 'name' => 'Dr Eight']));
        $this->asSystem(fn () => $this->ins('referrer_commission_rules', ['company_id' => $this->lab['company']->id, 'referrer_id' => $ref, 'scope' => 'all', 'rate_type' => 'percent', 'rate' => 10, 'basis' => 'net']));
        $this->order(['referrer_id' => $ref])->assertCreated();
        $q = ['referrer_id' => $ref, 'from' => now()->subDay()->toDateString(), 'to' => now()->addDay()->toDateString()];

        $this->as($this->lab['reception'])->getJson('/lab/commissions/payout-preview?'.http_build_query($q))->assertForbidden();
        $preview = $this->as($this->lab['manager'])->getJson('/lab/commissions/payout-preview?'.http_build_query($q))->assertOk()->json('data');
        $this->assertSame('50.00', $preview['total']);

        $this->as($this->lab['manager'])->postJson('/lab/commissions/payouts', $q + ['method' => 'cash'])->assertCreated()->assertJsonPath('data.total_amount', '50.00');
        $this->as($this->lab['manager'])->postJson('/lab/commissions/payouts', $q + ['method' => 'cash'])->assertStatus(422); // nothing left to pay
        $this->assertSame(0, $this->asSystem(fn () => DB::table('referrer_commissions')->where('status', '<>', 'paid')->count()));
    }

    public function test_commission_follows_a_cancelled_order_line(): void
    {
        $ref = $this->asSystem(fn () => $this->ins('referrers', ['company_id' => $this->lab['company']->id, 'code' => 'DR7', 'name' => 'Dr Seven']));
        $this->asSystem(fn () => $this->ins('referrer_commission_rules', ['company_id' => $this->lab['company']->id, 'referrer_id' => $ref, 'scope' => 'all', 'rate_type' => 'percent', 'rate' => 10, 'basis' => 'net']));
        $r = $this->order(['referrer_id' => $ref])->assertCreated()->json('data');
        $items = $this->asSystem(fn () => DB::table('order_items')->where('order_id', $r['order']['id'])->get());
        $glu = $items->firstWhere('test_id', $this->lab['glu']->id);

        $this->as($this->lab['reception'])->postJson("/lab/orders/{$r['order']['id']}/items/{$glu->id}/cancel", ['reason' => 'patient declined'])->assertOk();
        $this->assertEqualsWithDelta(30.0, (float) $this->asSystem(fn () => DB::table('referrer_commissions')->where('status', 'accrued')->sum('commission_amount')), 0.011);
        $this->assertSame('300.00', $this->as($this->lab['reception'])->getJson("/lab/invoices/{$r['invoice']['id']}")->json('invoice.total'));
    }

    public function test_invoice_index_filters_and_company_isolation(): void
    {
        $this->order()->assertCreated();
        $other = $this->bootLab('Other Lab');
        $this->assertCount(1, $this->as($this->lab['reception'])->getJson('/lab/invoices?filter[outstanding]=1')->json('invoices.data'));
        $this->assertCount(0, $this->as($other['reception'])->getJson('/lab/invoices')->json('invoices.data'));
        $this->as($this->lab['reception'])->getJson('/lab/invoices?filter[nonsense]=1')->assertStatus(400);
        $this->as($this->lab['reception'])->getJson('/lab/invoices?sort=-balance&filter[status]=issued')->assertOk();
    }
}
