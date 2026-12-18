<?php

namespace App\Services\Appointments;

use App\Exceptions\LabRuleViolation;
use App\Models\Appointment\Appointment;
use App\Models\Billing\ApprovalRequest;
use App\Models\Billing\Invoice;
use App\Models\Billing\Payment;
use App\Models\User;
use App\Services\Lab\ApprovalRequestService;
use App\Services\Lab\InvoiceService;
use App\Services\Lab\PaymentService;
use App\Services\Lab\ShiftService;
use App\Services\NumberSequenceService;
use App\Support\Lab\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The advance / deposit of a booking is a REAL payment (payments.appointment_id, no invoice yet), so the receipt number, the cashier shift and the
 * accounting auto-post (Dr cash / bank, Cr customer advances, through the normal PaymentPoster) all happen at the moment the money is taken.
 * Conversion moves that payment onto the invoice (the poster then re-points the credit from customer advances to receivables); an advance larger
 * than the invoice is split and the surplus stays on account. Cancelling a booking never silently keeps or loses money: the advance stays "held"
 * until a maker-checker refund is approved (existing refund approvals) or the patient uses it on an order.
 * Always call inside the caller's DB transaction.
 */
class AppointmentAdvanceService
{
    public function __construct(
        private NumberSequenceService $numbers, private ShiftService $shifts, private InvoiceService $invoices, private ApprovalRequestService $approvals, private PaymentService $payments,
    ) {}

    /** Take the deposit. One live advance per booking: a second one needs the first refunded (or used) first. */
    public function receive(Appointment $a, int $cents, string $method, ?string $reference, User $by): Payment
    {
        if ($cents <= 0) {
            throw new LabRuleViolation('An advance must be greater than zero.', 'advance_amount');
        }
        if (! in_array($method, PaymentService::METHODS, true)) {
            throw new LabRuleViolation('Unknown payment method.', 'payment_method');
        }
        if ($this->live($a)->isNotEmpty()) {
            throw new LabRuleViolation('This booking already has an advance. Refund it first to take a different amount.', 'advance_exists', 409);
        }

        $shift = $method === 'cash' ? $this->shifts->requireOpen($by) : $this->shifts->current($by);
        $payment = Payment::create([
            'receipt_no' => $this->numbers->next('receipt', $a->branch_id), 'branch_id' => $a->branch_id, 'appointment_id' => $a->id, 'patient_id' => $a->patient_id,
            'corporate_client_id' => null, 'shift_id' => $shift?->id, 'method' => $method, 'amount' => Money::fmt($cents),
            'reference' => $reference ?: 'Advance '.$a->appointment_no, 'received_at' => now(), 'received_by' => $by->getKey(),
        ]);
        $a->forceFill(['advance_amount' => Money::fmt($cents), 'advance_method' => $method, 'advance_reference' => $reference, 'advance_received_at' => now(), 'advance_received_by' => $by->getKey(), 'advance_payment_id' => $payment->id])->save();

        return $payment;
    }

    /**
     * Put the booking's unapplied advance(s) on a freshly issued invoice, oldest first, up to the invoice balance. A payment bigger than the
     * balance is split: the used part moves onto the invoice, the surplus becomes a new on-account receipt of the same booking.
     * Advances that were refunded (even partly) are never applied.
     *
     * @return list<Payment>
     */
    public function applyToInvoice(string $appointmentId, Invoice $invoice, User $by): array
    {
        $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
        $room = Money::cents($invoice->balance);
        $applied = [];

        $held = Payment::query()->where('appointment_id', $appointmentId)->whereNull('invoice_id')->where('status', 'posted')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('refunds')->whereColumn('refunds.payment_id', 'payments.id'))
            ->orderBy('received_at')->orderBy('id')->lockForUpdate()->get();

        foreach ($held as $p) {
            if ($room <= 0) {
                break;
            }
            $total = Money::cents($p->amount);
            $use = min($total, $room);
            if ($use < $total) {
                Payment::create([
                    'receipt_no' => $this->numbers->next('receipt', $p->branch_id), 'branch_id' => $p->branch_id, 'appointment_id' => $p->appointment_id, 'patient_id' => $p->patient_id,
                    'shift_id' => $p->shift_id, 'method' => $p->method, 'amount' => Money::fmt($total - $use), 'reference' => mb_substr('Balance of advance '.$p->receipt_no, 0, 100),
                    'received_at' => $p->received_at, 'received_by' => $p->received_by,
                ]);
            }
            $p->forceFill(['invoice_id' => $invoice->id, 'amount' => Money::fmt($use)])->save();
            $room -= $use;
            $applied[] = $p;
        }

        if ($applied !== []) {
            $this->invoices->refreshPaid($invoice);
            $this->payments->releaseHeldReports($invoice);
        }

        return $applied;
    }

    /** Open the (maker-checker) refund of everything the booking still holds. The approver is a different user with payments.refund. */
    public function requestRefund(Appointment $a, string $reason, User $by): ApprovalRequest
    {
        return DB::transaction(function () use ($a, $reason, $by) {
            $a = Appointment::query()->whereKey($a->id)->lockForUpdate()->firstOrFail();
            $held = $this->live($a)->first(fn ($p) => $p->invoice_id === null);
            if ($held === null) {
                throw new LabRuleViolation('There is no unused advance to refund on this booking.', 'no_advance', 409);
            }
            if (DB::table('approval_requests')->where('company_id', $a->company_id)->where('kind', 'refund')->where('subject_id', $held->id)->where('status', 'pending')->exists()) {
                throw new LabRuleViolation('A refund of this advance is already waiting for approval.', 'refund_pending', 409);
            }
            $request = $this->approvals->open('refund', ['amount' => $held->amount, 'method' => $held->method], $reason, $held->id, $by);
            DB::table('appointment_status_history')->insert([
                'id' => (string) Str::uuid7(), 'company_id' => $a->company_id, 'branch_id' => $a->branch_id, 'appointment_id' => $a->id, 'event' => 'advance_refund_req',
                'from_status' => $a->status, 'to_status' => $a->status, 'reason' => mb_substr($reason, 0, 255), 'actor_id' => $by->getKey(), 'meta' => json_encode(['payment_id' => $held->id, 'amount' => $held->amount]), 'created_at' => now(),
            ]);

            return $request;
        });
    }

    /**
     * none | held (unused, refundable) | applied (on an invoice) | refunded.
     *
     * @return array{status: string, amount: string, payment_id: ?string, receipt_no: ?string, held: string, applied: string, refunded: string}
     */
    public function state(Appointment $a): array
    {
        $rows = DB::table('payments as p')->where('p.company_id', $a->company_id)->where('p.appointment_id', $a->id)->where('p.status', 'posted')
            ->selectRaw('p.id, p.receipt_no, p.amount, p.invoice_id, (SELECT COALESCE(SUM(r.amount), 0) FROM refunds r WHERE r.payment_id = p.id AND r.company_id = p.company_id) AS refunded')->orderBy('p.received_at')->get();

        $held = $applied = $refunded = 0;
        foreach ($rows as $r) {
            $refunded += Money::cents($r->refunded);
            $left = Money::cents($r->amount) - Money::cents($r->refunded);
            $r->invoice_id === null ? $held += $left : $applied += $left;
        }
        $status = $rows->isEmpty() ? 'none' : ($held > 0 ? 'held' : ($applied > 0 ? 'applied' : 'refunded'));

        return ['status' => $status, 'amount' => Money::fmt($held + $applied + $refunded), 'payment_id' => $rows->first()?->id, 'receipt_no' => $rows->first()?->receipt_no,
            'held' => Money::fmt($held), 'applied' => Money::fmt($applied), 'refunded' => Money::fmt($refunded)];
    }

    /** Posted, not-yet-refunded advance payments of the booking. */
    private function live(Appointment $a)
    {
        return Payment::query()->where('appointment_id', $a->id)->where('status', 'posted')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('refunds')->whereColumn('refunds.payment_id', 'payments.id'))->get();
    }
}
