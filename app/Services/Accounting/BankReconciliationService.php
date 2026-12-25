<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingException;
use App\Models\Accounting\BankAccount;
use App\Models\Accounting\Reconciliation;
use App\Models\User;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Basic bank reconciliation: tick ledger lines of the bank's chart account against the statement. A line can be reconciled once. */
class BankReconciliationService
{
    /** Posted, not yet reconciled lines of the bank account. */
    public function unreconciled(BankAccount $bank, ?string $upTo = null)
    {
        return DB::table('accounting_journal_entry_lines as l')->join('accounting_journal_entries as e', fn ($j) => $j->on('e.id', '=', 'l.journal_entry_id')->on('e.company_id', '=', 'l.company_id'))
            ->leftJoin('accounting_reconciliation_lines as r', fn ($j) => $j->on('r.journal_line_id', '=', 'l.id')->on('r.company_id', '=', 'l.company_id'))
            ->where('l.company_id', $bank->company_id)->where('l.account_id', $bank->account_id)->where('l.is_posted', true)->whereNull('r.id')
            ->when($upTo, fn ($q) => $q->where('l.entry_date', '<=', $upTo))->orderBy('l.entry_date')->orderBy('e.chain_seq')
            ->select(['l.id', 'l.entry_date', 'e.voucher_number', 'l.description', 'e.description as entry_description', 'l.debit', 'l.credit', 'l.branch_id']);
    }

    /** @param  array{statement_date: string, statement_balance: string|float|int, line_ids: list<string>, notes?: ?string}  $d */
    public function reconcile(BankAccount $bank, array $d, User $by): Reconciliation
    {
        return DB::transaction(function () use ($bank, $d, $by) {
            $bank = BankAccount::query()->whereKey($bank->getKey())->lockForUpdate()->firstOrFail();

            $lines = DB::table('accounting_journal_entry_lines')->where('company_id', $bank->company_id)->where('account_id', $bank->account_id)->where('is_posted', true)
                ->whereIn('id', $d['line_ids'])->where('entry_date', '<=', $d['statement_date'])->lockForUpdate()->get(['id', 'debit', 'credit']);
            if ($lines->count() !== count(array_unique($d['line_ids']))) {
                throw new AccountingException('Some lines do not belong to this account, are not posted, or are dated after the statement.', 'recon_lines', 422);
            }
            if (DB::table('accounting_reconciliation_lines')->where('company_id', $bank->company_id)->whereIn('journal_line_id', $lines->pluck('id'))->exists()) {
                throw new AccountingException('Some lines were already reconciled.', 'recon_already', 409);
            }

            $cleared = Money::cents(DB::table('accounting_reconciliation_lines as r')->join('accounting_journal_entry_lines as l', 'l.id', '=', 'r.journal_line_id')
                ->where('r.company_id', $bank->company_id)->where('l.account_id', $bank->account_id)->sum(DB::raw('l.debit - l.credit')))
                + $lines->sum(fn ($l) => Money::cents($l->debit) - Money::cents($l->credit));
            $book = Money::cents(DB::table('accounting_journal_entry_lines')->where('company_id', $bank->company_id)->where('account_id', $bank->account_id)->where('is_posted', true)
                ->where('entry_date', '<=', $d['statement_date'])->sum(DB::raw('debit - credit')));
            $difference = Money::cents($d['statement_balance']) - $cleared;

            if ($difference !== 0) {
                throw new AccountingException('The ticked lines do not agree with the statement balance (difference '.Money::fmt($difference).'): tick the missing lines or fix the balance.', 'recon_difference', 422,
                    ['difference' => Money::fmt($difference), 'cleared_balance' => Money::fmt($cleared)]);
            }

            $rec = new Reconciliation(['bank_account_id' => $bank->id, 'statement_date' => $d['statement_date'], 'statement_balance' => Money::fmt(Money::cents($d['statement_balance'])),
                'book_balance' => Money::fmt($book), 'notes' => $d['notes'] ?? null]);
            $rec->forceFill(['created_by' => $by->getKey(), 'status' => 'completed', 'completed_at' => now(), 'completed_by' => $by->getKey()]);
            // the audit row carries the balances: file it under the branch of the bank account, not the branch the user happens to work in
            app(CurrentTenant::class)->runAs((string) $bank->company_id, $bank->branch_id, fn () => $rec->save());

            DB::table('accounting_reconciliation_lines')->insert($lines->map(fn ($l) => [
                'id' => Str::uuid7()->toString(), 'company_id' => $bank->company_id, 'reconciliation_id' => $rec->id, 'journal_line_id' => $l->id, 'created_at' => now(),
            ])->all());

            return $rec->refresh();
        });
    }
}
