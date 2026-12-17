<?php

namespace App\Services\Accounting\Reports;

use App\Services\Accounting\ReportScope;

/** Profit and loss side by side per branch or per department (cost centre). One query each; unassigned lines show as "Unallocated". */
class DimensionPnlReport extends LedgerReport
{
    /** @return array<string, mixed> */
    public function byBranch(ReportScope $s, string $from, string $to): array
    {
        return $this->run($s, 'branch', 'l.branch_id', 'branches', 'branch_pnl', $from, $to);
    }

    /** @return array<string, mixed> */
    public function byDepartment(ReportScope $s, string $from, string $to): array
    {
        return $this->run($s, 'department', 'l.department_id', 'departments', 'department_pnl', $from, $to);
    }

    private function run(ReportScope $s, string $dimension, string $column, string $table, string $report, string $from, string $to): array
    {
        [$from, $to] = [$this->date($from), $this->date($to)];

        $rows = $this->lines($s)->leftJoin("{$table} as d", fn ($j) => $j->on('d.id', '=', $column)->on('d.company_id', '=', 'l.company_id'))
            ->where('t.report_group', 'IncomeStatement')->whereBetween('l.entry_date', [$from, $to])
            ->groupBy($column, 'd.name', 'a.section')->selectRaw("{$column} AS dim_id, d.name AS dim_name, a.section, COALESCE(SUM(l.debit - l.credit), 0) AS net")->get();

        $by = [];
        foreach ($rows as $r) {
            $key = $r->dim_id ?? 'none';
            $by[$key] ??= ['id' => $r->dim_id, 'name' => $r->dim_name ?? 'Unallocated'] + array_fill_keys(IncomeStatementReport::SECTIONS, 0);
            $net = $this->cents($r->net);
            // revenue and other income are credit balances, the rest debit balances
            $by[$key][$r->section] += in_array($r->section, ['revenue', 'other_income'], true) ? -$net : $net;
        }

        $totals = array_fill_keys([...IncomeStatementReport::SECTIONS, 'net_revenue', 'gross_profit', 'operating_profit', 'net_profit'], 0);
        $out = [];
        foreach ($by as $row) {
            $row['net_revenue'] = $row['revenue'] - $row['contra_revenue'];
            $row['gross_profit'] = $row['net_revenue'] - $row['cost_of_services'];
            $row['operating_profit'] = $row['gross_profit'] - $row['operating_expense'];
            $row['net_profit'] = $row['operating_profit'] + $row['other_income'] - $row['other_expense'];
            foreach ($totals as $k => $_) {
                $totals[$k] += $row[$k];
            }
            $out[] = array_map(fn ($v) => is_int($v) ? $this->fmt($v) : $v, $row);
        }
        usort($out, fn ($a, $b) => $b['net_revenue'] <=> $a['net_revenue']);

        return $this->withScope(['report' => $report, 'dimension' => $dimension, 'from' => $from, 'to' => $to, 'rows' => $out, 'totals' => array_map(fn ($v) => $this->fmt($v), $totals)], $s);
    }
}
