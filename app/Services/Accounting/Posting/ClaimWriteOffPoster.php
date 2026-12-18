<?php

namespace App\Services\Accounting\Posting;

use Illuminate\Support\Facades\DB;

/**
 * Money the lab gives up on an insurer claim: Dr contractual adjustment (agreed price cut / short payment) or bad debt (cannot be collected);
 * Cr insurer receivable against the claim's invoice. Written off amounts are never edited, only added.
 */
class ClaimWriteOffPoster extends SourcePoster
{
    public function type(): string
    {
        return 'claim_write_off';
    }

    public function state(string $companyId, string $id, bool $posted): ?SourceState
    {
        $w = DB::table('claim_write_offs as w')->join('claims as c', fn ($j) => $j->on('c.id', '=', 'w.claim_id')->on('c.company_id', '=', 'w.company_id'))
            ->where('w.company_id', $companyId)->where('w.id', $id)->first(['w.*', 'c.claim_no', 'c.invoice_id', 'c.insurer_id']);
        if ($w === null) {
            return null;
        }

        $state = new SourceState($w->branch_id, $this->day($companyId, $w->created_at), 'JV', 'written_off', "Claim {$w->claim_no} write-off ({$w->kind})", $w->claim_no);
        $cents = $this->cents($w->amount);
        $state->add($this->roles->accountId($companyId, $w->kind === 'bad_debt' ? 'bad_debt' : 'contractual_adjustment'), $cents);
        $state->add($this->roles->accountId($companyId, 'ar_insurer'), -$cents, null, null, $this->parties->forEntity($companyId, 'insurer', $w->insurer_id), 'invoice', $w->invoice_id);

        return $state;
    }
}
