<?php

namespace App\Services\Lab;

use App\Events\Accounting\AccountingSourceChanged;
use App\Exceptions\LabRuleViolation;
use App\Models\Billing\Discount;
use App\Models\Billing\Invoice;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\NumberSequenceService;
use App\Support\Lab\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Invoice header + lines, discount allocation and paid-amount bookkeeping. Money is integer cents internally. */
class InvoiceService
{
    public function __construct(private NumberSequenceService $numbers, private CommissionService $commissions) {}

    /**
     * Issue the invoice of an order. Lines carry the snapshot prices; extra lines (home-collection charge) have no order_item_id.
     *
     * @param  list<array{order_item_id: ?string, description: string, unit_cents: int}>  $lines
     * @param  array{insurer_id: string, cents: int, credit_days: int}|null  $insurer  the insurer's share of the invoice (the patient owes only the rest)
     */
    public function issueForOrder(Order $order, array $lines, User $by, ?object $corporate = null, ?array $insurer = null): Invoice
    {
        $subtotal = array_sum(array_column($lines, 'unit_cents'));
        $due = $corporate !== null ? now()->addDays((int) $corporate->payment_terms_days)->toDateString() : ($insurer !== null && $insurer['cents'] > 0 ? now()->addDays($insurer['credit_days'])->toDateString() : null);

        $invoice = new Invoice([
            'invoice_no' => $this->numbers->next('invoice', $order->branch_id),
            'order_id' => $order->id,
            'patient_id' => $order->patient_id,
            'corporate_client_id' => $order->corporate_client_id,
            'due_date' => $due,
            'subtotal' => Money::fmt($subtotal),
            'discount_total' => '0.00',
        ]);
        $invoice->branch_id = $order->branch_id;
        $invoice->forceFill(['status' => 'issued', 'issued_at' => now(), 'created_by' => $by->getKey()] + ($insurer !== null && $insurer['cents'] > 0 ? ['insurer_id' => $insurer['insurer_id'], 'insurer_share' => Money::fmt($insurer['cents'])] : []))->save();

        $now = now();
        DB::table('invoice_items')->insert(array_map(fn ($l) => [
            'id' => Str::uuid7()->toString(), 'company_id' => $invoice->company_id, 'invoice_id' => $invoice->id, 'order_item_id' => $l['order_item_id'],
            'description' => mb_substr($l['description'], 0, 255), 'quantity' => 1, 'unit_price' => Money::fmt($l['unit_cents']), 'discount_amount' => 0, 'tax_rate' => 0, 'tax_amount' => 0,
        ], $lines));
        event(new AccountingSourceChanged($invoice->company_id, 'invoice', $invoice->id)); // accounting: the lines now exist, post the invoice

        return $invoice->refresh();
    }

    /**
     * Apply a discount of $amountCents spread over the not yet discounted test/package lines (or only $onlyInvoiceItemId).
     * Writes the discounts row; the caller records coupon/waiver specifics through $link.
     *
     * @param  array{source?: string, coupon_id?: ?string, waiver_id?: ?string, type_key?: ?string, type_name?: ?string}  $link
     */
    public function applyDiscount(Invoice $invoice, int $amountCents, string $mode, float $value, string $reason, User $requestedBy, ?User $approvedBy, array $link = [], ?string $onlyInvoiceItemId = null): Discount
    {
        if ($amountCents <= 0) {
            throw new LabRuleViolation('The discount must be greater than zero.', 'discount_zero');
        }

        $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
        if (! in_array($invoice->status, ['issued', 'partially_paid', 'paid'], true)) {
            throw new LabRuleViolation("A {$invoice->status} invoice cannot be discounted.", 'invoice_not_open');
        }

        $lines = DB::table('invoice_items')->where('company_id', $invoice->company_id)->where('invoice_id', $invoice->id)->whereNotNull('order_item_id')
            ->when($onlyInvoiceItemId, fn ($q) => $q->where('id', $onlyInvoiceItemId))->orderBy('id')->lockForUpdate()->get(['id', 'quantity', 'unit_price', 'discount_amount']);

        $room = $lines->map(fn ($l) => max(0, Money::cents((float) $l->quantity * (float) $l->unit_price) - Money::cents($l->discount_amount)))->all();
        if ($amountCents > array_sum($room)) {
            throw new LabRuleViolation('The discount is larger than what is left to discount on this invoice.', 'discount_exceeds', 422, ['available' => Money::fmt(array_sum($room))]);
        }

        $newDiscountTotal = Money::cents($invoice->discount_total) + $amountCents;
        $newTotal = Money::cents($invoice->subtotal) - $newDiscountTotal + Money::cents($invoice->tax_total);
        if ($newTotal < Money::cents($invoice->amount_paid)) {
            throw new LabRuleViolation('The patient has already paid more than the discounted total; refund the difference first.', 'refund_required', 422, ['refundable' => Money::fmt(Money::cents($invoice->amount_paid) - $newTotal)]);
        }

        foreach (Money::allocate($amountCents, $room) as $i => $part) {
            if ($part > 0) {
                DB::table('invoice_items')->forCompany()->where('id', $lines[$i]->id)->update(['discount_amount' => Money::fmt(Money::cents($lines[$i]->discount_amount) + $part)]);
            }
        }

        $discount = Discount::create([
            'invoice_id' => $invoice->id, 'invoice_item_id' => $onlyInvoiceItemId, 'mode' => $mode, 'value' => $value, 'amount' => Money::fmt($amountCents),
            'reason' => mb_substr($reason, 0, 255), 'requested_by' => $requestedBy->getKey(), 'approved_by' => $approvedBy?->getKey(), 'approved_at' => $approvedBy ? now() : null,
            'source' => $link['source'] ?? 'manual', 'coupon_id' => $link['coupon_id'] ?? null, 'waiver_id' => $link['waiver_id'] ?? null,
            'type_key' => $link['type_key'] ?? null, 'type_name' => $link['type_name'] ?? null,
        ]);

        $invoice->forceFill(['discount_total' => Money::fmt($newDiscountTotal)])->save();
        $this->refreshPaid($invoice);
        $this->commissions->recalculateInvoice($invoice->id);

        return $discount;
    }

    /** Recompute amount_paid = posted payments minus refunds, then status. Call inside the transaction that changed money. */
    public function refreshPaid(Invoice $invoice): Invoice
    {
        $paid = DB::table('payments')->where('company_id', $invoice->company_id)->where('invoice_id', $invoice->id)->where('status', 'posted')->sum('amount');
        $refunded = DB::table('refunds as r')->join('payments as p', 'p.id', '=', 'r.payment_id')->where('p.company_id', $invoice->company_id)->where('p.invoice_id', $invoice->id)->where('p.status', 'posted')->sum('r.amount');

        $net = Money::fmt(max(0, Money::cents($paid) - Money::cents($refunded)));
        if (in_array($invoice->status, ['issued', 'partially_paid', 'paid'], true)) {
            $invoice->syncAmountPaid($net);
        }

        return $invoice;
    }

    /** Remove one test/package line (item cancelled before work started). Refuses when the patient has paid more than the new total. */
    public function removeLine(Invoice $invoice, string $orderItemId): void
    {
        $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
        $line = DB::table('invoice_items')->where('company_id', $invoice->company_id)->where('invoice_id', $invoice->id)->where('order_item_id', $orderItemId)->first();
        if ($line === null) {
            return;
        }

        $gross = Money::cents((float) $line->quantity * (float) $line->unit_price);
        $disc = Money::cents($line->discount_amount);
        $newSubtotal = Money::cents($invoice->subtotal) - $gross;
        $newDiscount = Money::cents($invoice->discount_total) - $disc;
        $newTotal = $newSubtotal - $newDiscount + Money::cents($invoice->tax_total);

        if ($newTotal < Money::cents($invoice->amount_paid)) {
            throw new LabRuleViolation('Refund the extra payment before removing this test.', 'refund_required', 422, ['refundable' => Money::fmt(Money::cents($invoice->amount_paid) - $newTotal)]);
        }

        // accrued / cancelled commission rows point at the line; approved or paid ones are frozen and keep the line alive
        if (DB::table('referrer_commissions')->forCompany()->where('invoice_item_id', $line->id)->whereIn('status', ['approved', 'paid'])->exists()) {
            throw new LabRuleViolation('Commission for this test was already approved or paid; it cannot be removed.', 'commission_locked');
        }
        DB::table('referrer_commissions')->forCompany()->where('invoice_item_id', $line->id)->delete();
        DB::table('invoice_items')->forCompany()->where('id', $line->id)->delete();
        $invoice->forceFill(['subtotal' => Money::fmt($newSubtotal), 'discount_total' => Money::fmt($newDiscount)])->save();
        $this->refreshPaid($invoice);
    }

    /** @param  list<array{order_item_id: ?string, description: string, unit_cents: int}>  $lines */
    public function addLines(Invoice $invoice, array $lines): void
    {
        $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
        if (! in_array($invoice->status, ['issued', 'partially_paid', 'paid'], true)) {
            throw new LabRuleViolation("A {$invoice->status} invoice cannot take new lines.", 'invoice_not_open');
        }

        DB::table('invoice_items')->insert(array_map(fn ($l) => [
            'id' => Str::uuid7()->toString(), 'company_id' => $invoice->company_id, 'invoice_id' => $invoice->id, 'order_item_id' => $l['order_item_id'],
            'description' => mb_substr($l['description'], 0, 255), 'quantity' => 1, 'unit_price' => Money::fmt($l['unit_cents']), 'discount_amount' => 0, 'tax_rate' => 0, 'tax_amount' => 0,
        ], $lines));

        $invoice->forceFill(['subtotal' => Money::fmt(Money::cents($invoice->subtotal) + array_sum(array_column($lines, 'unit_cents')))])->save();
        $this->refreshPaid($invoice);
    }
}
