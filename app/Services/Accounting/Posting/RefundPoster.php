<?php

namespace App\Services\Accounting\Posting;

use Illuminate\Support\Facades\DB;

/** Refund of a receipt: Dr receivable (or customer advances for an on-account receipt); Cr cash / bank / card clearing / wallet. */
class RefundPoster extends SourcePoster
{
    public function type(): string
    {
        return 'refund';
    }

    public function state(string $companyId, string $id, bool $posted): ?SourceState
    {
        $r = DB::table('refunds as r')->join('payments as p', fn ($j) => $j->on('p.id', '=', 'r.payment_id')->on('p.company_id', '=', 'r.company_id'))
            ->where('r.company_id', $companyId)->where('r.id', $id)
            ->first(['r.branch_id', 'r.refund_no', 'r.refunded_at', 'r.method', 'r.amount', 'p.invoice_id', 'p.patient_id', 'p.corporate_client_id']);
        if ($r === null) {
            return null;
        }

        $state = new SourceState($r->branch_id, $this->day($companyId, $r->refunded_at), 'PV', 'refunded', "Refund {$r->refund_no}", $r->refund_no);
        $cents = $this->cents($r->amount);
        $state->add($this->moneyAccount($companyId, $r->method, $r->branch_id), -$cents);

        if ($r->invoice_id !== null) {
            $inv = DB::table('invoices')->where('company_id', $companyId)->where('id', $r->invoice_id)->first(['corporate_client_id', 'patient_id']);
            [$ar, $party] = $this->receivable($companyId, $inv->corporate_client_id, $inv->patient_id);
            $state->add($ar, $cents, null, null, $party, 'invoice', $r->invoice_id);
        } else {
            $party = $r->corporate_client_id !== null ? $this->parties->forEntity($companyId, 'corporate', $r->corporate_client_id) : $this->parties->forEntity($companyId, 'patient', $r->patient_id);
            $state->add($this->roles->accountId($companyId, 'customer_advances'), $cents, null, null, $party);
        }

        return $state;
    }
}
