<?php

namespace App\Services\Accounting\Posting;

use Illuminate\Support\Facades\DB;

/**
 * Cashier shift close: the cash counted differs from the cash the books expect. Shortage: Dr cash over/short, Cr cash. Overage: the reverse.
 * (Day close is a read-only summary of the same shifts; the variance is posted once, when each shift closes.)
 */
class ShiftPoster extends SourcePoster
{
    public function type(): string
    {
        return 'cashier_shift';
    }

    public function state(string $companyId, string $id, bool $posted): ?SourceState
    {
        $s = DB::table('cashier_shifts')->where('company_id', $companyId)->where('id', $id)->first();
        if ($s === null || $s->status !== 'closed') {
            return null;
        }

        $state = new SourceState($s->branch_id, $this->day($companyId, $s->closed_at), 'CV', 'closed', 'Cash variance of shift closed '.$this->day($companyId, $s->closed_at), null);
        $variance = $this->cents($s->counted_cash) - $this->cents($s->expected_cash);

        if ($variance !== 0) {
            $state->add($this->roles->accountId($companyId, 'cash_over_short'), -$variance);
            $state->add($this->roles->accountId($companyId, 'cash', $s->branch_id), $variance);
        }

        return $state;
    }
}
