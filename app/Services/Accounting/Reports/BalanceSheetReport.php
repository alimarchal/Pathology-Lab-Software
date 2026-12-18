<?php

namespace App\Services\Accounting\Reports;

use App\Services\Accounting\ReportScope;
use Illuminate\Support\Facades\DB;

/**
 * Balance sheet as of a date. One query over all posted lines up to the date. Profit and loss accounts are not closed at year end in this
 * ledger, so equity shows "earnings of previous years" and "earnings of the current financial year" computed from them; that is why
 * assets = liabilities + equity holds at any date without closing entries.
 */
class BalanceSheetReport extends LedgerReport
{
    /** @return array<string, mixed> */
    public function run(ReportScope $s, string $asOf): array
    {
        $asOf = $this->date($asOf);
        $fy = $this->fiscalYearStart($s->companyId, $asOf);

        $sums = $this->linesByAccount($s)->where('l.entry_date', '<=', $asOf)->groupBy('l.account_id')
            ->selectRaw('l.account_id, COALESCE(SUM(l.debit - l.credit), 0) AS total, COALESCE(SUM(l.debit - l.credit) FILTER (WHERE l.entry_date >= ?), 0) AS this_year', [$fy]);

        $rows = DB::query()->fromSub($sums, 'x')
            ->join('accounting_chart_of_accounts as a', fn ($j) => $j->on('a.id', '=', 'x.account_id')->where('a.company_id', $s->companyId))
            ->join('accounting_account_types as t', 't.id', '=', 'a.account_type_id')
            ->orderBy('a.code')
            ->selectRaw('a.id, a.code, a.name, a.section, a.normal_balance, t.code AS type, t.report_group, x.total, x.this_year')->get();

        $sec = array_fill_keys(['current_asset', 'noncurrent_asset', 'current_liability', 'noncurrent_liability', 'equity'], ['accounts' => [], 'total' => 0]);
        $profitTotal = 0;
        $profitThisYear = 0;

        foreach ($rows as $r) {
            $total = $this->cents($r->total);
            if ($r->report_group === 'IncomeStatement') {
                $profitTotal -= $total;
                $profitThisYear -= $this->cents($r->this_year);

                continue;
            }
            if ($total === 0) {
                continue;
            }
            $amount = $this->natural($r->normal_balance, $total);
            $sec[$r->section]['accounts'][] = ['account_id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'amount' => $amount];
            $sec[$r->section]['total'] += $amount;
        }

        $previousYears = $profitTotal - $profitThisYear;
        $equityTotal = $sec['equity']['total'] + $previousYears + $profitThisYear;
        $assets = $sec['current_asset']['total'] + $sec['noncurrent_asset']['total'];
        $liabilities = $sec['current_liability']['total'] + $sec['noncurrent_liability']['total'];

        $format = fn (array $x) => ['total' => $this->fmt($x['total']), 'accounts' => array_map(fn ($a) => ['amount' => $this->fmt($a['amount'])] + $a, $x['accounts'])];

        return $this->withScope([
            'report' => 'balance_sheet', 'as_of' => $asOf, 'financial_year_start' => $fy,
            'assets' => ['current' => $format($sec['current_asset']), 'noncurrent' => $format($sec['noncurrent_asset']), 'total' => $this->fmt($assets)],
            'liabilities' => ['current' => $format($sec['current_liability']), 'noncurrent' => $format($sec['noncurrent_liability']), 'total' => $this->fmt($liabilities)],
            'equity' => array_merge($format($sec['equity']), ['earnings_previous_years' => $this->fmt($previousYears), 'earnings_current_year' => $this->fmt($profitThisYear), 'total' => $this->fmt($equityTotal)]),
            'liabilities_and_equity' => $this->fmt($liabilities + $equityTotal),
            'balanced' => $assets === $liabilities + $equityTotal,
        ], $s);
    }
}
