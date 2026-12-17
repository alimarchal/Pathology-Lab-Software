<?php

namespace App\Services\Accounting\Reports;

use App\Services\Accounting\ReportScope;

/**
 * Cash flow statement, direct method: every entry that touches a cash/bank/clearing account (accounts flagged cash_flow = 'cash') is classified
 * by the OTHER side of the entry (operating / investing / financing, from the account's cash_flow tag or its section). Two queries:
 * the classified movements and the opening/closing cash.
 */
class CashFlowReport extends LedgerReport
{
    /** @return array<string, mixed> */
    public function run(ReportScope $s, string $from, string $to): array
    {
        [$from, $to] = [$this->date($from), $this->date($to)];

        $moves = $this->lines($s)->whereBetween('l.entry_date', [$from, $to])->where(fn ($q) => $q->whereNull('a.cash_flow')->orWhere('a.cash_flow', '<>', 'cash'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('accounting_journal_entry_lines as c')
                ->join('accounting_chart_of_accounts as ca', fn ($j) => $j->on('ca.id', '=', 'c.account_id')->on('ca.company_id', '=', 'c.company_id'))
                ->whereColumn('c.journal_entry_id', 'l.journal_entry_id')->whereColumn('c.company_id', 'l.company_id')->where('ca.cash_flow', 'cash'))
            ->groupBy('a.id', 'a.code', 'a.name', 'a.cash_flow', 'a.section')->orderBy('a.code')
            ->selectRaw("a.id, a.code, a.name, COALESCE(a.cash_flow, CASE a.section WHEN 'noncurrent_asset' THEN 'investing' WHEN 'noncurrent_liability' THEN 'financing' WHEN 'equity' THEN 'financing' ELSE 'operating' END) AS category,
                COALESCE(SUM(l.credit - l.debit), 0) AS effect")->get();

        $cash = $this->lines($s)->where('a.cash_flow', 'cash')->where('l.entry_date', '<=', $to)
            ->selectRaw('COALESCE(SUM(l.debit - l.credit) FILTER (WHERE l.entry_date < ?), 0) AS opening, COALESCE(SUM(l.debit - l.credit), 0) AS closing', [$from])->first();

        $cat = array_fill_keys(['operating', 'investing', 'financing'], ['total' => 0, 'lines' => []]);
        foreach ($moves as $m) {
            $e = $this->cents($m->effect);
            if ($e === 0) {
                continue;
            }
            $cat[$m->category]['total'] += $e;
            $cat[$m->category]['lines'][] = ['account_id' => $m->id, 'code' => $m->code, 'name' => $m->name, 'amount' => $this->fmt($e)];
        }

        $net = array_sum(array_column($cat, 'total'));
        $opening = $this->cents($cash->opening);
        $closing = $this->cents($cash->closing);

        return $this->withScope([
            'report' => 'cash_flow', 'method' => 'direct', 'from' => $from, 'to' => $to,
            'operating' => ['total' => $this->fmt($cat['operating']['total']), 'lines' => $cat['operating']['lines']],
            'investing' => ['total' => $this->fmt($cat['investing']['total']), 'lines' => $cat['investing']['lines']],
            'financing' => ['total' => $this->fmt($cat['financing']['total']), 'lines' => $cat['financing']['lines']],
            'net_change' => $this->fmt($net), 'opening_cash' => $this->fmt($opening), 'closing_cash' => $this->fmt($closing),
            'reconciles' => $opening + $net === $closing,
        ], $s);
    }
}
