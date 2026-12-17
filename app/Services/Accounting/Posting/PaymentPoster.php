<?php

namespace App\Services\Accounting\Posting;

use Illuminate\Support\Facades\DB;

/** Receipt: Dr cash / bank / card clearing / wallet; Cr receivable (invoice reference) or, without an invoice, customer advances. A voided receipt posts the mirror. */
class PaymentPoster extends SourcePoster
{
    public function type(): string
    {
        return 'payment';
    }

    public function state(string $companyId, string $id, bool $posted): ?SourceState
    {
        $p = DB::table('payments')->where('company_id', $companyId)->where('id', $id)->first();
        if ($p === null) {
            return null;
        }

        $state = new SourceState($p->branch_id, $this->day($companyId, $p->received_at), 'RV', 'received', "Receipt {$p->receipt_no}", $p->receipt_no);
        if ($p->status !== 'posted') {
            return $state;
        }

        $cents = $this->cents($p->amount);
        $state->add($this->moneyAccount($companyId, $p->method, $p->branch_id), $cents);

        if ($p->invoice_id !== null) {
            $inv = DB::table('invoices')->where('company_id', $companyId)->where('id', $p->invoice_id)->first(['corporate_client_id', 'patient_id']);
            [$ar, $party] = $this->receivable($companyId, $inv->corporate_client_id, $inv->patient_id);
            $state->add($ar, -$cents, null, null, $party, 'invoice', $p->invoice_id);
        } else {
            $party = $p->corporate_client_id !== null ? $this->parties->forEntity($companyId, 'corporate', $p->corporate_client_id) : $this->parties->forEntity($companyId, 'patient', $p->patient_id);
            $state->add($this->roles->accountId($companyId, 'customer_advances'), -$cents, null, null, $party);
        }

        return $state;
    }
}
