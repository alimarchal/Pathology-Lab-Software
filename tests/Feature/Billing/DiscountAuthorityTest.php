<?php

namespace Tests\Feature\Billing;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Who may give how much discount, what approval changes on the invoice and what happens when the maths no longer works. */
class DiscountAuthorityTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab('Discount Lab');
        $this->asSystem(function () {
            DB::table('discount_policies')->where('company_id', $this->lab['company']->id)->delete();
            $this->ins('discount_policies', ['company_id' => $this->lab['company']->id, 'scope_type' => 'role', 'scope_name' => 'Receptionist', 'max_percent' => 5, 'max_amount' => 100, 'requires_reason' => true]);
        });
        $this->openShift($this->lab);
    }

    /** HB 300 + GLU 200 = 500. */
    private function order(array $over = []): TestResponse
    {
        return $this->as($this->lab['reception'])->postJson('/lab/orders', $over + [
            'patient_id' => $this->patient($this->lab)->id,
            'items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['glu']->id]],
        ]);
    }

    private function invoice(string $id): object
    {
        return $this->asSystem(fn () => DB::table('invoices')->where('id', $id)->first());
    }

    public function test_a_discount_exactly_at_the_limit_is_direct_and_one_step_above_waits_for_a_second_person(): void
    {
        $at = $this->order(['discount' => ['mode' => 'percent', 'value' => 5, 'reason' => 'regular customer']])->assertCreated()->json('data');
        $this->assertSame('475.00', $at['invoice']['total']);
        $this->assertSame([], $at['pending_approvals']);

        $above = $this->order(['discount' => ['mode' => 'percent', 'value' => 5.01, 'reason' => 'regular customer']])->assertCreated()->json('data');
        $this->assertSame('500.00', $above['invoice']['total'], 'nothing is applied while it waits');
        $this->assertCount(1, $above['pending_approvals']);

        $amount = $this->order(['discount' => ['mode' => 'amount', 'value' => 25, 'reason' => 'regular customer']])->assertCreated()->json('data');
        $this->assertSame('475.00', $amount['invoice']['total'], '25 of 500 is exactly 5%');
    }

    public function test_the_best_limit_among_a_users_roles_wins_and_a_user_without_any_policy_cannot_discount_alone(): void
    {
        $this->asSystem(fn () => DB::table('discount_policies')->where('company_id', $this->lab['company']->id)->delete());

        // no policy row at all: even 1% needs a second person
        $r = $this->order(['discount' => ['mode' => 'percent', 'value' => 1, 'reason' => 'friend of owner']])->assertCreated()->json('data');
        $this->assertSame('500.00', $r['invoice']['total']);
        $this->assertCount(1, $r['pending_approvals']);

        $this->asSystem(fn () => $this->ins('discount_policies', ['company_id' => $this->lab['company']->id, 'scope_type' => 'role', 'scope_name' => 'Receptionist', 'max_percent' => 2, 'requires_reason' => false]));
        $this->asSystem(fn () => $this->ins('discount_policies', ['company_id' => $this->lab['company']->id, 'scope_type' => 'role', 'scope_name' => 'Branch Manager', 'max_percent' => 30, 'requires_reason' => false]));

        $this->assertSame('490.00', $this->order(['discount' => ['mode' => 'percent', 'value' => 2, 'reason' => 'x y z']])->assertCreated()->json('data.invoice.total'));
        $this->assertCount(1, $this->order(['discount' => ['mode' => 'percent', 'value' => 3, 'reason' => 'x y z']])->assertCreated()->json('data.pending_approvals'));
        $this->assertSame('350.00', $this->as($this->lab['manager'])->postJson('/lab/orders', [
            'patient_id' => $this->patient($this->lab)->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['glu']->id]],
            'discount' => ['mode' => 'percent', 'value' => 30, 'reason' => 'camp day'],
        ])->assertCreated()->json('data.invoice.total'));
    }

    public function test_an_approved_discount_spreads_to_the_cent_over_the_lines_and_closes_a_part_paid_invoice(): void
    {
        $r = $this->order(['discount' => ['mode' => 'amount', 'value' => 33.33, 'reason' => 'senior citizen'], 'payments' => [['method' => 'card', 'amount' => 400]]])->assertCreated()->json('data');
        $inv = $r['invoice']['id'];
        $id = $r['pending_approvals'][0]['id'];
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/approve")->assertOk();

        $row = $this->invoice($inv);
        $this->assertSame('33.33', $row->discount_total);
        $this->assertSame('466.67', $row->total);
        $this->assertSame('66.67', $row->balance);
        $lines = $this->asSystem(fn () => (float) DB::table('invoice_items')->where('invoice_id', $inv)->sum('discount_amount'));
        $this->assertEqualsWithDelta(33.33, $lines, 0.0001, 'the line discounts add up to the invoice discount, no cent lost or invented');

        // a second discount that wipes out the rest of the balance makes the invoice paid
        $r2 = $this->order(['payments' => [['method' => 'card', 'amount' => 400]]])->assertCreated()->json('data');
        $req = $this->as($this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'discount', 'subject_id' => $r2['invoice']['id'], 'reason' => 'doctors family', 'payload' => ['mode' => 'amount', 'value' => 100]])->assertCreated()->json('data.id');
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$req}/approve")->assertOk();
        $this->assertSame('paid', $this->invoice($r2['invoice']['id'])->status);
        $this->assertSame('0.00', $this->invoice($r2['invoice']['id'])->balance);
    }

    public function test_approving_a_discount_on_an_invoice_that_is_already_paid_in_full_is_refused_and_changes_nothing(): void
    {
        $r = $this->order(['payments' => [['method' => 'card', 'amount' => 500]]])->assertCreated()->json('data');
        $req = $this->as($this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'discount', 'subject_id' => $r['invoice']['id'], 'reason' => 'asked after paying', 'payload' => ['mode' => 'percent', 'value' => 20]])->assertCreated()->json('data.id');

        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$req}/approve")->assertStatus(422)->assertJsonPath('reason', 'refund_required')->assertJsonPath('context.refundable', '100.00');

        $row = $this->invoice($r['invoice']['id']);
        $this->assertSame(['500.00', '500.00', 'paid'], [$row->total, $row->amount_paid, $row->status]);
        $this->assertSame(0, $this->asSystem(fn () => DB::table('discounts')->count()));
        $this->assertSame(0.0, $this->asSystem(fn () => (float) DB::table('invoice_items')->where('invoice_id', $r['invoice']['id'])->sum('discount_amount')));
        $this->assertSame('pending', $this->asSystem(fn () => DB::table('approval_requests')->where('id', $req)->value('status')));
    }

    public function test_a_discount_request_larger_than_the_bill_or_on_a_void_invoice_is_refused_up_front(): void
    {
        $r = $this->order()->assertCreated()->json('data');
        $ask = fn (array $payload) => $this->as($this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'discount', 'subject_id' => $r['invoice']['id'], 'reason' => 'too generous', 'payload' => $payload]);

        $ask(['mode' => 'amount', 'value' => 500.01])->assertStatus(422)->assertJsonPath('reason', 'discount_exceeds')->assertJsonPath('context.available', '500.00');
        $ask(['mode' => 'percent', 'value' => 100.5])->assertStatus(422);
        $ask(['mode' => 'amount', 'value' => 0])->assertStatus(422);
        $ask(['mode' => 'amount', 'value' => -10])->assertStatus(422);
        $ask(['mode' => 'weird', 'value' => 10])->assertStatus(422);
        $this->assertSame(0, $this->asSystem(fn () => DB::table('approval_requests')->count()));

        $this->asSystem(fn () => DB::table('invoices')->where('id', $r['invoice']['id'])->update(['status' => 'void', 'voided_at' => now()]));
        $ask(['mode' => 'amount', 'value' => 10])->assertStatus(422)->assertJsonPath('reason', 'invoice_not_open');
    }

    public function test_the_whole_bill_can_be_given_away_but_only_once(): void
    {
        $r = $this->order()->assertCreated()->json('data');
        $ask = fn (float $v) => $this->as($this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'discount', 'subject_id' => $r['invoice']['id'], 'reason' => 'charity case', 'payload' => ['mode' => 'amount', 'value' => $v]]);

        $id = $ask(500)->assertCreated()->json('data.id');
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/approve")->assertOk();
        $this->assertSame('0.00', $this->invoice($r['invoice']['id'])->total);
        $this->assertSame('0.00', $this->invoice($r['invoice']['id'])->balance, 'nothing is left to collect, whatever the status label says');

        $ask(1)->assertStatus(422)->assertJsonPath('reason', 'discount_exceeds')->assertJsonPath('context.available', '0.00');
    }

    public function test_a_waiver_other_than_the_owner_category_cannot_be_approved_by_the_person_asking(): void
    {
        $r = $this->order()->assertCreated()->json('data');
        $inv = $r['invoice']['id'];

        $this->as($this->lab['manager'])->postJson("/lab/invoices/{$inv}/waive", ['category' => 'charity', 'amount' => 100, 'reason' => 'poor patient'])->assertForbidden();
        $this->as($this->lab['reception'])->postJson("/lab/invoices/{$inv}/waive", ['category' => 'owner', 'amount' => 100, 'reason' => 'owner decision'])->assertForbidden();
        $this->assertSame('500.00', $this->invoice($inv)->total);
        $this->assertSame(0, $this->asSystem(fn () => DB::table('waivers')->count()));

        $this->as($this->lab['owner'])->postJson("/lab/invoices/{$inv}/waive", ['category' => 'owner', 'amount' => 100, 'reason' => 'owner decision'])->assertCreated();
        $this->assertSame('400.00', $this->invoice($inv)->total);
    }
}
