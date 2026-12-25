<?php

namespace App\Services\Accounting\Reports;

use App\Services\Accounting\ReportScope;
use Illuminate\Support\Facades\DB;

/**
 * General ledger (several accounts) and account statement (one account, optionally one party): opening balance, every posted line with a running
 * balance in the account's natural direction, closing balance. Two queries: the opening/closing aggregate and the (paged) rows.
 */
class StatementReport extends LedgerReport
{
    /** @return array<string, mixed> */
    public function account(ReportScope $s, string $accountId, string $from, string $to, ?string $partyId = null, int $page = 1, int $perPage = 100): array
    {
        [$from, $to] = [$this->date($from), $this->date($to)];
        $account = DB::table('accounting_chart_of_accounts')->where('company_id', $s->companyId)->where('id', $accountId)->first(['id', 'code', 'name', 'normal_balance']);
        abort_if($account === null, 404);

        $scope = fn () => $this->lines($s)->where('l.account_id', $accountId)->when($partyId, fn ($q) => $q->where('l.party_id', $partyId));

        $agg = $scope()->where('l.entry_date', '<=', $to)->selectRaw('COALESCE(SUM(l.debit - l.credit) FILTER (WHERE l.entry_date < ?), 0) AS opening,
            COALESCE(SUM(l.debit) FILTER (WHERE l.entry_date >= ?), 0) AS debits, COALESCE(SUM(l.credit) FILTER (WHERE l.entry_date >= ?), 0) AS credits,
            COUNT(*) FILTER (WHERE l.entry_date >= ?) AS n', [$from, $from, $from, $from])->first();

        $opening = $this->cents($agg->opening);
        $sub = $scope()->join('accounting_journal_entries as e', fn ($j) => $j->on('e.id', '=', 'l.journal_entry_id')->on('e.company_id', '=', 'l.company_id'))
            ->leftJoin('branches as b', fn ($j) => $j->on('b.id', '=', 'l.branch_id')->on('b.company_id', '=', 'l.company_id'))
            ->whereBetween('l.entry_date', [$from, $to])
            ->selectRaw('l.id, l.entry_date, e.voucher_number, e.chain_seq, e.description AS entry_description, l.description, l.debit, l.credit, b.code AS branch_code, l.party_id, l.ref_type, l.ref_id,
                SUM(l.debit - l.credit) OVER (ORDER BY l.entry_date, e.chain_seq, l.line_no ROWS UNBOUNDED PRECEDING) AS running');

        $rows = DB::query()->fromSub($sub, 't')->orderBy('t.entry_date')->orderBy('t.chain_seq')->orderBy('t.id')->offset(($page - 1) * $perPage)->limit($perPage)->get();

        return $this->withScope([
            'report' => $partyId ? 'party_statement' : 'account_statement', 'account' => ['id' => $account->id, 'code' => $account->code, 'name' => $account->name, 'normal_balance' => $account->normal_balance],
            'party_id' => $partyId, 'from' => $from, 'to' => $to, 'page' => $page, 'per_page' => $perPage, 'total_lines' => (int) $agg->n,
            'opening_balance' => $this->fmt($this->natural($account->normal_balance, $opening)),
            'total_debit' => $this->fmt($this->cents($agg->debits)), 'total_credit' => $this->fmt($this->cents($agg->credits)),
            'closing_balance' => $this->fmt($this->natural($account->normal_balance, $opening + $this->cents($agg->debits) - $this->cents($agg->credits))),
            'rows' => $rows->map(fn ($r) => [
                'line_id' => $r->id, 'date' => $r->entry_date, 'voucher' => $r->voucher_number, 'description' => $r->description ?: $r->entry_description, 'branch' => $r->branch_code,
                'debit' => $this->fmt($this->cents($r->debit)), 'credit' => $this->fmt($this->cents($r->credit)), 'party_id' => $r->party_id, 'ref_type' => $r->ref_type, 'ref_id' => $r->ref_id,
                'balance' => $this->fmt($this->natural($account->normal_balance, $opening + $this->cents($r->running))),
            ])->all(),
        ], $s);
    }

    /**
     * General ledger: the statements of every account with activity in the period (or of the given accounts), each capped at $perAccount rows.
     * Two queries in total (per-account totals, then the rows with a running balance per account).
     *
     * @param  list<string>|null  $accountIds
     * @return array<string, mixed>
     */
    public function general(ReportScope $s, string $from, string $to, ?array $accountIds = null, int $perAccount = 200): array
    {
        [$from, $to] = [$this->date($from), $this->date($to)];

        $totals = $this->lines($s)->where('l.entry_date', '<=', $to)->when($accountIds, fn ($q) => $q->whereIn('l.account_id', $accountIds))
            ->groupBy('a.id', 'a.code', 'a.name', 'a.normal_balance')->orderBy('a.code')->havingRaw('COUNT(*) FILTER (WHERE l.entry_date >= ?) > 0', [$from])
            ->selectRaw('a.id, a.code, a.name, a.normal_balance, COALESCE(SUM(l.debit - l.credit) FILTER (WHERE l.entry_date < ?), 0) AS opening,
                COALESCE(SUM(l.debit) FILTER (WHERE l.entry_date >= ?), 0) AS debits, COALESCE(SUM(l.credit) FILTER (WHERE l.entry_date >= ?), 0) AS credits,
                COUNT(*) FILTER (WHERE l.entry_date >= ?) AS n', [$from, $from, $from, $from])->limit(500)->get();

        $sub = $this->lines($s)->join('accounting_journal_entries as e', fn ($j) => $j->on('e.id', '=', 'l.journal_entry_id')->on('e.company_id', '=', 'l.company_id'))
            ->whereBetween('l.entry_date', [$from, $to])->whereIn('l.account_id', $totals->pluck('id')->all())
            ->selectRaw('l.account_id, l.id, l.entry_date, e.voucher_number, e.chain_seq, e.description AS entry_description, l.description, l.debit, l.credit, l.branch_id,
                SUM(l.debit - l.credit) OVER (PARTITION BY l.account_id ORDER BY l.entry_date, e.chain_seq, l.line_no ROWS UNBOUNDED PRECEDING) AS running,
                ROW_NUMBER() OVER (PARTITION BY l.account_id ORDER BY l.entry_date, e.chain_seq, l.line_no) AS rn');
        $sql = 'SELECT t.* FROM ('.$sub->toSql().') t WHERE t.rn <= ? ORDER BY t.account_id, t.entry_date, t.chain_seq, t.id';
        $rows = collect(DB::select($sql, [...$sub->getBindings(), $perAccount]))->groupBy('account_id');

        $accounts = $totals->map(function ($a) use ($rows, $perAccount) {
            $opening = $this->cents($a->opening);

            return [
                'account' => ['id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'normal_balance' => $a->normal_balance],
                'opening_balance' => $this->fmt($this->natural($a->normal_balance, $opening)),
                'total_debit' => $this->fmt($this->cents($a->debits)), 'total_credit' => $this->fmt($this->cents($a->credits)),
                'closing_balance' => $this->fmt($this->natural($a->normal_balance, $opening + $this->cents($a->debits) - $this->cents($a->credits))),
                'total_lines' => (int) $a->n, 'truncated' => (int) $a->n > $perAccount,
                'rows' => $rows->get($a->id, collect())->map(fn ($r) => [
                    'line_id' => $r->id, 'date' => $r->entry_date, 'voucher' => $r->voucher_number, 'description' => $r->description ?: $r->entry_description, 'branch_id' => $r->branch_id,
                    'debit' => $this->fmt($this->cents($r->debit)), 'credit' => $this->fmt($this->cents($r->credit)),
                    'balance' => $this->fmt($this->natural($a->normal_balance, $opening + $this->cents($r->running))),
                ])->values()->all(),
            ];
        })->all();

        return $this->withScope(['report' => 'general_ledger', 'from' => $from, 'to' => $to, 'accounts' => $accounts, 'truncated' => $totals->count() === 500], $s);
    }
}
