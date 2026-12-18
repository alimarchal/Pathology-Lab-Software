<?php

namespace App\Services\Accounting\Posting;

use Illuminate\Support\Facades\DB;

/**
 * Money received from an insurer: Dr bank / cash for the whole payment; Cr insurer receivable for each claim it was applied to (against that claim's
 * invoice, so the invoice ageing and the claim agree); anything not applied yet is held as an advance from the insurer (Cr customer advances).
 * A voided remittance has an empty state, so the engine reverses everything it posted.
 */
class InsurerRemittancePoster extends SourcePoster
{
    public function type(): string
    {
        return 'insurer_remittance';
    }

    public function state(string $companyId, string $id, bool $posted): ?SourceState
    {
        $r = DB::table('insurer_remittances')->where('company_id', $companyId)->where('id', $id)->first();
        if ($r === null) {
            return null;
        }

        $state = new SourceState($r->branch_id, $this->at((string) $r->received_on), 'RV', 'received', "Insurer payment {$r->remittance_no} ref {$r->reference}", $r->remittance_no);
        if ($r->status === 'void') {
            return $state;
        }

        $cents = $this->cents($r->amount);
        $party = $this->parties->forEntity($companyId, 'insurer', $r->insurer_id);
        $state->add($this->moneyAccount($companyId, 'bank', $r->branch_id, $r->bank_account_id), $cents);

        $applied = 0;
        $rows = DB::table('remittance_allocations as a')->join('claims as c', fn ($j) => $j->on('c.id', '=', 'a.claim_id')->on('c.company_id', '=', 'a.company_id'))
            ->where('a.company_id', $companyId)->where('a.remittance_id', $id)->groupBy('c.invoice_id')->selectRaw('c.invoice_id, SUM(a.amount) AS amount')->get();
        foreach ($rows as $row) {
            $part = $this->cents($row->amount);
            $applied += $part;
            $state->add($this->roles->accountId($companyId, 'ar_insurer'), -$part, null, null, $party, 'invoice', $row->invoice_id);
        }

        if ($cents - $applied > 0) {
            $state->add($this->roles->accountId($companyId, 'customer_advances'), -($cents - $applied), null, null, $party);
        }

        return $state;
    }
}
