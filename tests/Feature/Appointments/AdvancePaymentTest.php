<?php

namespace Tests\Feature\Appointments;

use App\Services\Accounting\ChartSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsAppointments;
use Tests\TestCase;

/** The advance of a booking is a real payment: receipt, shift, accounting post, conversion onto the invoice, cancel / refund. */
class AdvancePaymentTest extends TestCase
{
    use BuildsAccountingWorld, BuildsAppointments, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootApt();
        app(ChartSeeder::class)->seed($this->lab['company']->id);
        $this->openShift($this->lab);
    }

    private function cash(): string
    {
        return $this->balance($this->lab, 'cash', $this->lab['branch']->id, null, true);
    }

    private function bookWithAdvance(int $amount = 200, array $over = []): string
    {
        return $this->book($this->lab, $this->lab['reception'], $over + ['advance_amount' => $amount, 'advance_method' => 'cash'])->assertCreated()->json('data.id');
    }

    public function test_booking_with_an_advance_creates_a_real_payment_and_posts_it_to_customer_advances(): void
    {
        $id = $this->bookWithAdvance(200);

        $p = DB::table('payments')->where('appointment_id', $id)->first();
        $this->assertNotNull($p);
        $this->assertSame('200.00', (string) $p->amount);
        $this->assertNull($p->invoice_id);
        $this->assertNotNull($p->shift_id);
        $this->assertNotEmpty($p->receipt_no);
        $this->assertSame($p->id, DB::table('appointments')->where('id', $id)->value('advance_payment_id'));

        // Dr cash 200, Cr customer advances 200: balanced, posted in the same transaction
        $this->assertSame('200.00', $this->cash());
        $this->assertSame('-200.00', $this->balance($this->lab, 'customer_advances'));
        $this->assertSame(1, DB::table('accounting_journal_entries')->where('source_type', 'payment')->where('source_id', $p->id)->count());
        $this->assertSame(['200.00', '200.00'], $this->ledgerTotals($this->lab));
        $this->assertSame(1, DB::table('appointment_status_history')->where('appointment_id', $id)->where('event', 'advance_received')->count());

        $this->as($this->lab['reception'])->getJson("/appointments/{$id}")->assertOk()->assertJsonPath('appointment.advance.status', 'held')->assertJsonPath('appointment.advance.held', '200.00');
    }

    public function test_cash_advance_needs_an_open_shift_and_nothing_is_written_without_one(): void
    {
        DB::table('cashier_shifts')->delete();
        $r = $this->book($this->lab, $this->lab['reception'], ['advance_amount' => 100, 'advance_method' => 'cash']);
        $r->assertStatus(409);
        $this->assertSame(0, DB::table('appointments')->count());
        $this->assertSame(0, DB::table('payments')->count());

        // a card advance does not need the drawer
        $this->book($this->lab, $this->lab['reception'], ['advance_amount' => 100, 'advance_method' => 'card'])->assertCreated();
        $this->assertSame(1, DB::table('payments')->where('method', 'card')->count());
    }

    public function test_saving_the_form_again_does_not_take_the_advance_twice_but_a_different_amount_is_refused(): void
    {
        $id = $this->bookWithAdvance(200);
        $this->as($this->lab['reception'])->putJson("/appointments/{$id}", ['advance_amount' => 200, 'advance_method' => 'cash', 'notes' => 'same'])->assertOk();
        $this->assertSame(1, DB::table('payments')->where('appointment_id', $id)->count());

        $this->as($this->lab['reception'])->putJson("/appointments/{$id}", ['advance_amount' => 350, 'advance_method' => 'cash'])->assertStatus(409)->assertJsonPath('reason', 'advance_exists');
        $this->assertSame('200.00', $this->cash());
    }

    public function test_conversion_moves_the_same_payment_onto_the_invoice_and_reclassifies_the_credit(): void
    {
        $id = $this->bookWithAdvance(200);
        $paymentId = DB::table('payments')->where('appointment_id', $id)->value('id');

        $r = $this->as($this->lab['reception'])->postJson("/appointments/{$id}/convert", [])->assertCreated();
        $invoiceId = $r->json('data.invoice.id');

        $this->assertSame(1, DB::table('payments')->count(), 'no second payment is created');
        $this->assertSame($invoiceId, DB::table('payments')->where('id', $paymentId)->value('invoice_id'));
        $this->assertSame('200.00', (string) DB::table('invoices')->where('id', $invoiceId)->value('amount_paid'));
        $this->assertSame('100.00', (string) $r->json('data.invoice.balance')); // Hb 300 - 200
        // the credit moved from customer advances to receivables; cash is untouched
        $this->assertSame('0.00', $this->balance($this->lab, 'customer_advances'));
        $this->assertSame('200.00', $this->cash());
        $this->assertSame('100.00', $this->balance($this->lab, 'ar'));
        [$d, $c] = $this->ledgerTotals($this->lab);
        $this->assertSame($d, $c);
        $this->assertSame('applied', $this->as($this->lab['reception'])->getJson("/appointments/{$id}")->json('appointment.advance.status'));
    }

    public function test_an_advance_bigger_than_the_invoice_is_split_and_the_surplus_stays_on_account(): void
    {
        $id = $this->bookWithAdvance(450);
        $r = $this->as($this->lab['reception'])->postJson("/appointments/{$id}/convert", [])->assertCreated();

        $this->assertSame('0.00', (string) $r->json('data.invoice.balance'));
        $rows = DB::table('payments')->where('appointment_id', $id)->orderBy('amount')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['150.00', '300.00'], $rows->map(fn ($p) => (string) $p->amount)->all());
        $this->assertSame($r->json('data.invoice.id'), $rows[1]->invoice_id);
        $this->assertNull($rows[0]->invoice_id);
        $this->assertNotSame($rows[0]->receipt_no, $rows[1]->receipt_no);
        $this->assertSame('-150.00', $this->balance($this->lab, 'customer_advances'));
        $this->assertSame('450.00', $this->cash());
        $state = $this->as($this->lab['reception'])->getJson("/appointments/{$id}")->json('appointment.advance');
        $this->assertSame('held', $state['status']);
        $this->assertSame('150.00', $state['held']);
        $this->assertSame('300.00', $state['applied']);
    }

    public function test_cancel_keeps_the_advance_held_and_records_it_then_a_second_user_approves_the_refund(): void
    {
        $id = $this->bookWithAdvance(200);
        $this->as($this->lab['reception'])->postJson("/appointments/{$id}/cancel", ['reason' => 'Patient travelled'])->assertOk()->assertJsonPath('data.advance.status', 'held');
        $this->assertSame(1, DB::table('appointment_status_history')->where('appointment_id', $id)->where('event', 'advance_held')->count());
        $this->assertSame('-200.00', $this->balance($this->lab, 'customer_advances'));

        // maker files, a different user with payments.refund approves; the existing maker-checker rules apply
        $req = $this->as($this->lab['reception'])->postJson("/appointments/{$id}/advance/refund", ['reason' => 'Booking cancelled'])->assertOk()->json('data.approval_request_id');
        $this->as($this->lab['reception'])->postJson("/appointments/{$id}/advance/refund", ['reason' => 'again'])->assertStatus(409)->assertJsonPath('reason', 'refund_pending');
        $this->as($this->lab['reception'])->postJson("/lab/approvals/{$req}/approve")->assertForbidden();
        $this->openShift($this->lab, $this->lab['manager']);
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$req}/approve", ['note' => 'ok'])->assertOk();

        $this->assertSame(1, DB::table('refunds')->count());
        $this->assertSame('200.00', (string) DB::table('refunds')->value('amount'));
        $this->assertSame('0.00', $this->balance($this->lab, 'customer_advances'));
        $this->assertSame('0.00', $this->cash());
        $this->assertSame('refunded', $this->as($this->lab['reception'])->getJson("/appointments/{$id}")->json('appointment.advance.status'));
        $this->as($this->lab['reception'])->postJson("/appointments/{$id}/advance/refund", ['reason' => 'nothing left'])->assertStatus(409)->assertJsonPath('reason', 'no_advance');
    }

    public function test_cancel_can_open_the_refund_request_in_the_same_step(): void
    {
        $id = $this->bookWithAdvance(150);
        $this->as($this->lab['reception'])->postJson("/appointments/{$id}/cancel", ['reason' => 'Changed mind', 'refund_advance' => true])->assertOk();
        $this->assertSame(1, DB::table('approval_requests')->where('kind', 'refund')->where('status', 'pending')->count());
        $this->assertSame(1, DB::table('appointment_status_history')->where('appointment_id', $id)->where('event', 'advance_refund_req')->count());

        // a role without payments.create cannot ask for it
        $id2 = $this->bookWithAdvance(100, ['slot_start' => '11:00']);
        $this->as($this->lab['phleb'])->postJson("/appointments/{$id2}/cancel", ['reason' => 'x', 'refund_advance' => true])->assertForbidden();
    }

    public function test_a_refunded_advance_is_never_applied_and_a_new_one_can_be_taken(): void
    {
        $id = $this->bookWithAdvance(200);
        $req = $this->as($this->lab['reception'])->postJson("/appointments/{$id}/advance/refund", ['reason' => 'Patient asked'])->assertOk()->json('data.approval_request_id');
        $this->openShift($this->lab, $this->lab['manager']);
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$req}/approve")->assertOk();

        $this->as($this->lab['reception'])->putJson("/appointments/{$id}", ['advance_amount' => 100, 'advance_method' => 'cash'])->assertOk();
        $r = $this->as($this->lab['reception'])->postJson("/appointments/{$id}/convert", [])->assertCreated();

        $applied = DB::table('payments')->where('invoice_id', $r->json('data.invoice.id'))->get();
        $this->assertCount(1, $applied);
        $this->assertSame('100.00', (string) $applied[0]->amount);
        $this->assertSame('0.00', $this->balance($this->lab, 'customer_advances'));
    }

    public function test_other_company_cannot_see_or_refund_the_advance(): void
    {
        $id = $this->bookWithAdvance(200);
        $this->forgetLogin();
        $other = $this->bootApt('Other Lab');
        $this->openShift($other);
        $this->as($other['reception'])->postJson("/appointments/{$id}/advance/refund", ['reason' => 'sneaky'])->assertNotFound();
        $this->as($other['reception'])->getJson("/appointments/{$id}")->assertNotFound();
        $this->assertSame(0, DB::table('approval_requests')->count());
    }
}
