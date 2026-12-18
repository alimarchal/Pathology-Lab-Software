<?php

namespace App\Listeners\Accounting;

use App\Events\Accounting\AccountingSourceChanged;
use App\Models\Accounting\PartyPayment;
use App\Models\Billing\CashierShift;
use App\Models\Billing\CommissionPayout;
use App\Models\Billing\Invoice;
use App\Models\Billing\Payment;
use App\Models\Billing\Refund;
use Illuminate\Database\Eloquent\Model;

/**
 * Model-event layer: billing code keeps writing invoices, payments, refunds, payouts and shifts exactly as before; these hooks tell the
 * accounting layer that a source changed. Writes that bypass Eloquent (invoice lines, commissions, stock movements) announce themselves
 * with AccountingSourceChanged from the one line each of those services dispatches.
 */
class ObserveSourceModels
{
    public static function register(): void
    {
        $tell = fn (string $type) => fn (Model $m) => event(new AccountingSourceChanged((string) $m->getAttribute('company_id'), $type, (string) $m->getKey()));

        // paid/partially_paid flips and amount_paid refreshes do not change what the books say; money, issue and void do
        Invoice::saved(fn (Invoice $m) => ($m->wasRecentlyCreated || $m->wasChanged(['issued_at', 'subtotal', 'discount_total', 'tax_total', 'insurer_share']) || ($m->status === 'void' && $m->wasChanged('status'))) ? $tell('invoice')($m) : null);
        Payment::saved(fn (Payment $m) => ($m->wasRecentlyCreated || $m->wasChanged(['status', 'amount', 'method', 'invoice_id'])) ? $tell('payment')($m) : null);
        Refund::created($tell('refund'));
        CommissionPayout::saved(fn (CommissionPayout $m) => ($m->wasRecentlyCreated || $m->wasChanged(['status', 'total_amount', 'method'])) ? $tell('commission_payout')($m) : null);
        CashierShift::saved(fn (CashierShift $m) => $m->wasChanged('status') ? $tell('cashier_shift')($m) : null);
        PartyPayment::saved(fn (PartyPayment $m) => ($m->wasRecentlyCreated || $m->wasChanged(['status', 'amount'])) ? $tell('party_payment')($m) : null);
    }
}
