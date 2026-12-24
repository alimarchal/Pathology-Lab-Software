<?php

namespace App\Services\Lab;

use App\Exceptions\LabRuleViolation;
use App\Models\Billing\Invoice;
use App\Models\Billing\Payment;
use App\Models\Billing\Refund;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\Accounting\LedgerChainService;
use App\Services\NumberSequenceService;
use App\Services\Reports\ReportLifecycleService;
use App\Support\Lab\Money;
use Illuminate\Support\Facades\DB;

/** Takes payments (cash needs an open shift) and posts approved refunds. Always call inside the caller's DB transaction. */
class PaymentService
{
    public const METHODS = ['cash', 'card', 'bank_transfer', 'cheque', 'wallet', 'online'];

    public function __construct(private NumberSequenceService $numbers, private ShiftService $shifts, private InvoiceService $invoices) {}

    public function record(Invoice $invoice, string $method, int $amountCents, User $by, ?string $reference = null): Payment
    {
        // lockForUpdate and the gapless receipt number both need a real transaction (tests hide this: they run inside one)
        return DB::transaction(function () use ($invoice, $method, $amountCents, $by, $reference) {
            app(LedgerChainService::class)->queue();

            return $this->recordLocked($invoice, $method, $amountCents, $by, $reference);
        });
    }

    private function recordLocked(Invoice $invoice, string $method, int $amountCents, User $by, ?string $reference): Payment
    {
        if (! in_array($method, self::METHODS, true)) {
            throw new LabRuleViolation('Unknown payment method.', 'payment_method');
        }
        if ($amountCents <= 0) {
            throw new LabRuleViolation('A payment must be greater than zero.', 'payment_amount');
        }

        $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
        if (! in_array($invoice->status, ['issued', 'partially_paid'], true)) {
            throw new LabRuleViolation($invoice->status === 'paid' ? 'This invoice is already fully paid.' : "A {$invoice->status} invoice cannot take payments.", 'invoice_not_payable');
        }
        if ($amountCents > Money::cents($invoice->balance)) {
            throw new LabRuleViolation('The payment is more than the amount due.', 'overpayment', 422, ['due' => Money::fmt(Money::cents($invoice->balance))]);
        }

        $shift = $method === 'cash' ? $this->shifts->requireOpen($by) : $this->shifts->current($by);

        $payment = Payment::create([
            'receipt_no' => $this->numbers->next('receipt', $invoice->branch_id),
            'invoice_id' => $invoice->id, 'patient_id' => $invoice->patient_id, 'corporate_client_id' => $invoice->corporate_client_id,
            'shift_id' => $shift?->id, 'method' => $method, 'amount' => Money::fmt($amountCents), 'reference' => $reference,
            'received_at' => now(), 'received_by' => $by->getKey(),
        ]);

        $this->invoices->refreshPaid($invoice);
        $this->releaseHeldReports($invoice);

        return $payment;
    }

    /** A payment may clear the hold on reports that were issued while the visit was unpaid (nothing happens when there is none). */
    public function releaseHeldReports(Invoice $invoice): void
    {
        if (DB::table('reports')->where('company_id', $invoice->company_id)->where('order_id', $invoice->order_id)->where('status', 'final')->whereNull('released_at')->exists()) {
            app(ReportLifecycleService::class)->releaseIfPaid(Order::query()->findOrFail($invoice->order_id));
        }
    }

    /** Approved refund of (part of) one payment. $creator asked for it, $approver decided; the DB forbids them being the same person. */
    public function refund(Payment $payment, int $amountCents, string $method, string $reason, User $creator, User $approver): Refund
    {
        $payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
        if ($payment->status !== 'posted') {
            throw new LabRuleViolation('Only a posted payment can be refunded.', 'payment_not_refundable');
        }
        if ($amountCents <= 0) {
            throw new LabRuleViolation('A refund must be greater than zero.', 'refund_amount');
        }

        $already = Money::cents(DB::table('refunds')->forCompany()->where('payment_id', $payment->id)->sum('amount'));
        $left = Money::cents($payment->amount) - $already;
        if ($amountCents > $left) {
            throw new LabRuleViolation('The refund is more than what is left of this payment.', 'refund_exceeds', 422, ['refundable' => Money::fmt($left)]);
        }

        $shift = null;
        if ($method === 'cash') {
            // cash leaves the drawer of whoever pays it out: the approver's open shift, else the requester's
            $shift = $this->shifts->current($approver) ?? $this->shifts->current($creator) ?? throw new LabRuleViolation('An open cashier shift is needed to pay a cash refund.', 'shift_required', 409);
        }

        $refund = Refund::post([
            'refund_no' => $this->numbers->next('refund', $payment->branch_id), 'payment_id' => $payment->id, 'shift_id' => $shift?->id,
            'method' => $method, 'amount' => Money::fmt($amountCents), 'reason' => mb_substr($reason, 0, 255), 'refunded_at' => now(), 'branch_id' => $payment->branch_id,
        ], $creator, $approver);

        if ($payment->invoice_id !== null) {
            $this->invoices->refreshPaid(Invoice::query()->whereKey($payment->invoice_id)->lockForUpdate()->firstOrFail());
        }

        return $refund;
    }
}
