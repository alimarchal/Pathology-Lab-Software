<?php

namespace App\Services\Accounting\Reports;

use App\Services\Accounting\ReportScope;

/** Statement of changes in equity: per equity account opening, contributions, withdrawals, closing, plus the profit of the period. One query. */
class EquityChangesReport extends LedgerReport
{
    /** @return array<string, mixed> */
    public function run(ReportScope $s, string $from, string $to): array
    {
        [$from, $to] = [$this->date($from), $this->date($to)];

        $rows = $this->lines($s)->where('l.entry_date', '<=', $to)->where(fn ($q) => $q->where('a.section', 'equity')->orWhere('t.report_group', 'IncomeStatement'))
            ->groupBy('a.id', 'a.code', 'a.name', 'a.section', 'a.normal_balance', 't.report_group')->orderBy('a.code')
            ->selectRaw('a.id, a.code, a.name, a.section, a.normal_balance, t.report_group,
                COALESCE(SUM(l.debit - l.credit) FILTER (WHERE l.entry_date < ?), 0) AS opening,
                COALESCE(SUM(l.credit) FILTER (WHERE l.entry_date >= ?), 0) AS credits,
                COALESCE(SUM(l.debit) FILTER (WHERE l.entry_date >= ?), 0) AS debits', [$from, $from, $from])->get();

        $accounts = [];
        $profitBefore = 0;
        $profitPeriod = 0;
        foreach ($rows as $r) {
            if ($r->report_group === 'IncomeStatement') {
                $profitBefore -= $this->cents($r->opening);
                $profitPeriod += $this->cents($r->credits) - $this->cents($r->debits);

                continue;
            }
            $opening = $this->natural($r->normal_balance, $this->cents($r->opening));
            $in = $r->normal_balance === 'credit' ? $this->cents($r->credits) : $this->cents($r->debits);
            $out = $r->normal_balance === 'credit' ? $this->cents($r->debits) : $this->cents($r->credits);
            if ($opening === 0 && $in === 0 && $out === 0) {
                continue;
            }
            $accounts[] = ['account_id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'opening' => $opening, 'increase' => $in, 'decrease' => $out, 'closing' => $opening + $in - $out];
        }

        $openingTotal = array_sum(array_column($accounts, 'opening')) + $profitBefore;
        $closingTotal = array_sum(array_column($accounts, 'closing')) + $profitBefore + $profitPeriod;

        return $this->withScope([
            'report' => 'equity_changes', 'from' => $from, 'to' => $to,
            'accounts' => array_map(fn ($a) => array_map(fn ($v) => is_int($v) ? $this->fmt($v) : $v, $a), $accounts),
            'earnings_brought_forward' => $this->fmt($profitBefore), 'profit_for_period' => $this->fmt($profitPeriod),
            'opening_equity' => $this->fmt($openingTotal), 'closing_equity' => $this->fmt($closingTotal),
        ], $s);
    }
}
