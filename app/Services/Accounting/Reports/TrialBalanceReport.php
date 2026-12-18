<?php

namespace App\Services\Accounting\Reports;

use App\Services\Accounting\ReportScope;
use Illuminate\Support\Facades\DB;

/** Trial balance for a period: opening balance, period movement, closing balance per account, each as debit or credit. One query. */
class TrialBalanceReport extends LedgerReport
{
    /** @return array<string, mixed> */
    public function run(ReportScope $s, string $from, string $to, bool $includeZero = false): array
    {
        [$from, $to] = [$this->date($from), $this->date($to)];

        $sums = $this->linesByAccount($s)->where('l.entry_date', '<=', $to)->groupBy('l.account_id')
            ->selectRaw('l.account_id,
                COALESCE(SUM(l.debit - l.credit) FILTER (WHERE l.entry_date < ?), 0) AS opening,
                COALESCE(SUM(l.debit) FILTER (WHERE l.entry_date >= ?), 0) AS period_debit,
                COALESCE(SUM(l.credit) FILTER (WHERE l.entry_date >= ?), 0) AS period_credit,
                COALESCE(SUM(l.debit - l.credit), 0) AS closing', [$from, $from, $from]);

        $rows = DB::query()->fromSub($sums, 'x')
            ->join('accounting_chart_of_accounts as a', fn ($j) => $j->on('a.id', '=', 'x.account_id')->where('a.company_id', $s->companyId))
            ->join('accounting_account_types as t', 't.id', '=', 'a.account_type_id')
            ->orderBy('a.code')
            ->selectRaw('a.id, a.code, a.name, a.parent_id, a.section, a.normal_balance, t.code AS type, x.opening, x.period_debit, x.period_credit, x.closing')->get();

        $out = [];
        $tot = ['opening_debit' => 0, 'opening_credit' => 0, 'debit' => 0, 'credit' => 0, 'closing_debit' => 0, 'closing_credit' => 0];

        foreach ($rows as $r) {
            [$open, $dr, $cr, $close] = [$this->cents($r->opening), $this->cents($r->period_debit), $this->cents($r->period_credit), $this->cents($r->closing)];
            if (! $includeZero && $open === 0 && $dr === 0 && $cr === 0 && $close === 0) {
                continue;
            }

            $row = [
                'account_id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'type' => $r->type, 'section' => $r->section,
                'opening_debit' => max($open, 0), 'opening_credit' => max(-$open, 0), 'debit' => $dr, 'credit' => $cr,
                'closing_debit' => max($close, 0), 'closing_credit' => max(-$close, 0),
            ];
            foreach ($tot as $k => $_) {
                $tot[$k] += $row[$k];
            }
            $out[] = array_map(fn ($v) => is_int($v) ? $this->fmt($v) : $v, $row);
        }

        return $this->withScope([
            'report' => 'trial_balance', 'from' => $from, 'to' => $to, 'rows' => $out,
            'totals' => array_map(fn ($v) => $this->fmt($v), $tot),
            'balanced' => $tot['closing_debit'] === $tot['closing_credit'] && $tot['debit'] === $tot['credit'] && $tot['opening_debit'] === $tot['opening_credit'],
        ], $s);
    }
}
