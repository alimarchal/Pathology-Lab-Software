<?php

namespace Tests\Feature\Billing;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Refunds through the maker-checker queue: cumulative limits, who may decide, what a failed approval leaves behind. */
class RefundApprovalTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab('Refund Lab');
        $this->openShift($this->lab);
    }

    /** A 500 invoice fully paid by one payment of $method; returns [invoice id, payment id]. */
    private function paidInvoice(string $method = 'card'): array
    {
        $r = $this->as($this->lab['reception'])->postJson('/lab/orders', [
            'patient_id' => $this->patient($this->lab)->id, 'collect_now' => true,
            'items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['glu']->id]],
            'payments' => [['method' => $method, 'amount' => 500]],
        ])->assertCreated();
        $inv = $r->json('data.invoice.id');

        return [$inv, $this->asSystem(fn () => DB::table('payments')->where('invoice_id', $inv)->value('id'))];
    }

    private function request(string $payment, float $amount, string $method = 'card', ?object $as = null): TestResponse
    {
        return $this->as($as ?? $this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'refund', 'subject_id' => $payment, 'reason' => 'patient cancelled', 'payload' => ['amount' => $amount, 'method' => $method]]);
    }

    private function invoiceRow(string $inv): object
    {
        return $this->asSystem(fn () => DB::table('invoices')->where('id', $inv)->first());
    }

    private function refundTotal(string $payment): string
    {
        return number_format((float) $this->asSystem(fn () => DB::table('refunds')->where('payment_id', $payment)->sum('amount')), 2, '.', '');
    }

    public function test_partial_refunds_add_up_to_the_payment_and_not_one_cent_more(): void
    {
        [$inv, $pay] = $this->paidInvoice();

        foreach ([200, 200] as $amount) {
            $id = $this->request($pay, $amount)->assertCreated()->json('data.id');
            $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/approve")->assertOk();
        }
        $this->assertSame('400.00', $this->refundTotal($pay));
        $this->assertSame('100.00', $this->invoiceRow($inv)->amount_paid);
        $this->assertSame('partially_paid', $this->invoiceRow($inv)->status);

        $this->request($pay, 100.01)->assertStatus(422)->assertJsonPath('reason', 'refund_exceeds')->assertJsonPath('context.refundable', '100.00');
        $last = $this->request($pay, 100)->assertCreated()->json('data.id');
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$last}/approve")->assertOk();

        $this->assertSame('500.00', $this->refundTotal($pay));
        $this->assertSame('0.00', $this->invoiceRow($inv)->amount_paid);
        $this->assertSame('issued', $this->invoiceRow($inv)->status, 'a fully refunded invoice is open again, not paid');
        $this->request($pay, 0.01)->assertStatus(422)->assertJsonPath('context.refundable', '0.00');
    }

    public function test_two_pending_requests_cannot_together_refund_more_than_was_paid(): void
    {
        [$inv, $pay] = $this->paidInvoice();
        $a = $this->request($pay, 400)->assertCreated()->json('data.id');
        $b = $this->request($pay, 400)->assertCreated()->json('data.id'); // each fits on its own while nothing is refunded yet

        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$a}/approve")->assertOk();
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$b}/approve")->assertStatus(422)->assertJsonPath('reason', 'refund_exceeds');

        $this->assertSame('400.00', $this->refundTotal($pay));
        $this->assertSame('pending', $this->asSystem(fn () => DB::table('approval_requests')->where('id', $b)->value('status')), 'the failed approval did not mark the request decided');
        $this->assertSame('100.00', $this->invoiceRow($inv)->amount_paid);
    }

    public function test_a_cash_refund_with_no_open_drawer_fails_whole_and_can_be_approved_once_a_shift_is_open(): void
    {
        [$inv, $pay] = $this->paidInvoice('cash');
        $maker = $this->staff($this->lab, 'Receptionist'); // never opened a shift
        $id = $this->request($pay, 150, 'cash', $maker)->assertCreated()->json('data.id');

        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/approve")->assertStatus(409)->assertJsonPath('reason', 'shift_required');
        $this->assertSame(0, $this->asSystem(fn () => DB::table('refunds')->count()));
        $this->assertSame('pending', $this->asSystem(fn () => DB::table('approval_requests')->where('id', $id)->value('status')));
        $this->assertSame('500.00', $this->invoiceRow($inv)->amount_paid);

        $this->openShift($this->lab, $this->lab['manager']);
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/approve")->assertOk();
        $this->assertSame('350.00', $this->invoiceRow($inv)->amount_paid);
        $shift = $this->asSystem(fn () => DB::table('refunds')->value('shift_id'));
        $this->assertSame('150.00', $this->as($this->lab['manager'])->getJson("/lab/shifts/{$shift}/summary")->json('data.refunds_by_method.cash'));
    }

    public function test_a_card_payment_may_be_refunded_by_another_method_but_never_by_an_unknown_one(): void
    {
        [, $pay] = $this->paidInvoice('card');
        $this->as($this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'refund', 'subject_id' => $pay, 'reason' => 'x y z', 'payload' => ['amount' => 50, 'method' => 'crypto']])->assertStatus(422);
        $this->as($this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'refund', 'subject_id' => $pay, 'reason' => 'x y z', 'payload' => ['amount' => 0, 'method' => 'card']])->assertStatus(422);
        $this->as($this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'refund', 'subject_id' => $pay, 'reason' => 'x', 'payload' => ['amount' => 5, 'method' => 'card']])->assertStatus(422); // reason too short
        $this->assertSame(0, $this->asSystem(fn () => DB::table('approval_requests')->count()));

        $id = $this->request($pay, 50, 'bank_transfer')->assertCreated()->json('data.id');
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/approve")->assertOk();
        $this->assertSame('bank_transfer', $this->asSystem(fn () => DB::table('refunds')->value('method')));
    }

    public function test_a_voided_payment_cannot_be_refunded(): void
    {
        [, $pay] = $this->paidInvoice();
        $this->asSystem(fn () => DB::table('payments')->where('id', $pay)->update(['status' => 'void', 'voided_at' => now(), 'voided_by' => $this->lab['owner']->id, 'void_reason' => 'entered twice']));
        $this->request($pay, 10)->assertStatus(422)->assertJsonPath('reason', 'refund_exceeds');
        $this->assertSame(0, $this->asSystem(fn () => DB::table('approval_requests')->count()));
    }

    public function test_who_may_ask_who_may_decide_and_who_may_withdraw(): void
    {
        [, $pay] = $this->paidInvoice();

        $this->request($pay, 10, 'card', $this->lab['tech'])->assertForbidden();
        $this->request($pay, 10, 'card', $this->lab['path'])->assertForbidden();

        $id = $this->request($pay, 100)->assertCreated()->json('data.id');
        $other = $this->staff($this->lab, 'Receptionist');
        $this->as($other)->postJson("/lab/approvals/{$id}/approve")->assertForbidden();   // a colleague without the refund permission
        $this->as($other)->postJson("/lab/approvals/{$id}/cancel")->assertForbidden();    // only the maker may withdraw
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/cancel")->assertForbidden();
        $this->as($this->lab['tech'])->postJson("/lab/approvals/{$id}/reject", ['reason' => 'not allowed here'])->assertForbidden();

        $rival = $this->createLab('Refund Rival');
        $this->as($rival['owner'])->postJson("/lab/approvals/{$id}/approve")->assertNotFound();
        $this->assertSame('pending', $this->asSystem(fn () => DB::table('approval_requests')->where('id', $id)->value('status')));

        $this->as($this->lab['reception'])->postJson("/lab/approvals/{$id}/cancel")->assertOk();
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/approve")->assertStatus(409)->assertJsonPath('reason', 'request_decided');
        $this->assertSame(0, $this->asSystem(fn () => DB::table('refunds')->count()));
    }

    public function test_a_rejected_refund_moves_no_money_and_a_new_request_may_follow(): void
    {
        [$inv, $pay] = $this->paidInvoice();
        $id = $this->request($pay, 500)->assertCreated()->json('data.id');
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/reject")->assertStatus(422); // a reason is mandatory
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/reject", ['reason' => 'test was already reported'])->assertOk();

        $this->assertSame('500.00', $this->invoiceRow($inv)->amount_paid);
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/approve")->assertStatus(409);
        $again = $this->request($pay, 100)->assertCreated()->json('data.id');
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$again}/approve")->assertOk();
        $this->assertSame('400.00', $this->invoiceRow($inv)->amount_paid);
    }

    public function test_each_refund_gets_the_next_refund_number_and_the_approver_is_recorded_not_the_maker(): void
    {
        [, $pay] = $this->paidInvoice();
        foreach ([10, 20] as $amount) {
            $id = $this->request($pay, $amount)->assertCreated()->json('data.id');
            $this->as($this->lab['manager'])->postJson("/lab/approvals/{$id}/approve")->assertOk();
        }
        $rows = $this->asSystem(fn () => DB::table('refunds')->orderBy('refunded_at')->orderBy('refund_no')->get());
        $this->assertCount(2, $rows);
        $this->assertSame((int) substr($rows[0]->refund_no, -5) + 1, (int) substr($rows[1]->refund_no, -5));
        foreach ($rows as $r) {
            $this->assertSame($this->lab['reception']->id, $r->created_by);
            $this->assertSame($this->lab['manager']->id, $r->approved_by);
        }
        $this->assertCount(2, array_unique(array_column($rows->all(), 'refund_no')));
    }
}
