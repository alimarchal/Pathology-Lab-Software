<?php

namespace App\Services\Accounting\Posting;

use Illuminate\Support\Facades\DB;

/** Commission payout: Dr commission payable (referrer); Cr cash / bank. */
class CommissionPayoutPoster extends SourcePoster
{
    public function type(): string
    {
        return 'commission_payout';
    }

    public function state(string $companyId, string $id, bool $posted): ?SourceState
    {
        $p = DB::table('commission_payouts')->where('company_id', $companyId)->where('id', $id)->first();
        if ($p === null || ($p->status === 'draft' && ! $posted)) {
            return null;
        }

        $state = new SourceState($p->branch_id, $this->day($companyId, $p->paid_at ?? $p->created_at), 'CM', 'paid', "Commission payout {$p->payout_no}", $p->payout_no);
        if ($p->status !== 'paid') {
            return $state;
        }

        $cents = $this->cents($p->total_amount);
        $state->add($this->roles->accountId($companyId, 'commission_payable'), $cents, null, null, $this->parties->forEntity($companyId, 'referrer', $p->referrer_id));
        $state->add($this->moneyAccount($companyId, $p->method, $p->branch_id), -$cents);

        return $state;
    }
}
