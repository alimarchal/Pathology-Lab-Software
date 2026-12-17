<?php

namespace App\Services\Accounting\Posting;

use App\Exceptions\AccountingException;
use App\Support\Lab\Money;
use Illuminate\Support\Facades\DB;

/**
 * Supplier payment: Dr payable, settling the oldest open goods receipts first (FIFO, recorded on the lines for ageing); Cr cash / bank.
 * Payment to a referrer: Dr commission payable. Customer receipt on account: Dr cash / bank, Cr customer advances.
 * The allocation is decided once, when the payment is first posted; later syncs leave it alone (a void mirrors it).
 */
class PartyPaymentPoster extends SourcePoster
{
    public function type(): string
    {
        return 'party_payment';
    }

    public function state(string $companyId, string $id, bool $posted): ?SourceState
    {
        $p = DB::table('accounting_party_payments as pp')->join('accounting_parties as party', fn ($j) => $j->on('party.id', '=', 'pp.party_id')->on('party.company_id', '=', 'pp.company_id'))
            ->where('pp.company_id', $companyId)->where('pp.id', $id)
            ->first(['pp.*', 'party.party_type']);
        if ($p === null) {
            return null;
        }

        $label = $p->direction === 'pay' ? 'Payment' : 'Receipt';
        $state = new SourceState($p->branch_id, $this->at((string) $p->paid_on), $p->direction === 'pay' ? 'PV' : 'RV', 'recorded', "{$label} to/from party".($p->reference ? " ref {$p->reference}" : ''), $p->reference);
        if ($p->status !== 'posted') {
            return $state;
        }
        if ($posted) {
            return new SourceState($p->branch_id, $state->date, $state->voucherType, $state->initialEvent, $state->description, $state->reference, keepAsIs: true);
        }

        $cents = $this->cents($p->amount);
        $money = $this->moneyAccount($companyId, $p->method, $p->branch_id, $p->bank_account_id);

        if ($p->direction === 'receive') {
            if (! in_array($p->party_type, ['patient', 'corporate'], true)) {
                throw new AccountingException('A receipt can only come from a patient or a corporate client.', 'party_payment_party', 422);
            }
            $state->add($money, $cents)->add($this->roles->accountId($companyId, 'customer_advances'), -$cents, null, null, $p->party_id);

            return $state;
        }

        if ($p->party_type === 'supplier') {
            $left = $cents;
            foreach ($this->openDocuments($companyId, $p->party_id) as $doc) {
                if ($left <= 0) {
                    break;
                }
                $take = min($left, $doc->open);
                $state->add($this->roles->accountId($companyId, 'ap'), $take, null, null, $p->party_id, 'goods_receipt', $doc->ref_id);
                $left -= $take;
            }
            if ($left > 0) {
                $state->add($this->roles->accountId($companyId, 'ap'), $left, null, null, $p->party_id);
            }
        } elseif ($p->party_type === 'referrer') {
            $state->add($this->roles->accountId($companyId, 'commission_payable'), $cents, null, null, $p->party_id);
        } else {
            throw new AccountingException('A payment can only go to a supplier or a referrer.', 'party_payment_party', 422);
        }

        $state->add($money, -$cents);

        return $state;
    }

    /** @return list<object{ref_id: string, open: int}> open goods receipts of a supplier, oldest first */
    private function openDocuments(string $companyId, string $partyId): array
    {
        $rows = DB::table('accounting_journal_entry_lines')->where('company_id', $companyId)->where('party_id', $partyId)->where('is_posted', true)->where('ref_type', 'goods_receipt')
            ->groupBy('ref_id')->havingRaw('SUM(credit - debit) > 0')->orderByRaw('MIN(entry_date), MIN(ref_id::text)')->selectRaw('ref_id, SUM(credit - debit) AS open')->get();

        return $rows->map(fn ($r) => (object) ['ref_id' => $r->ref_id, 'open' => Money::cents($r->open)])->all();
    }
}
