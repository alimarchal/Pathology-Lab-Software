<?php

namespace App\Services\Accounting\Reports;

use App\Services\Accounting\ReportScope;

/**
 * Income statement (profit and loss) of a period, optionally next to the previous period of the same length. One query.
 * Revenue by department - discounts allowed = net revenue; - cost of services = gross profit; - operating expenses = operating profit;
 * + other income - other expenses = net profit.
 */
class IncomeStatementReport extends LedgerReport
{
    public const SECTIONS = ['revenue', 'contra_revenue', 'cost_of_services', 'operating_expense', 'other_income', 'other_expense'];

    /** @return array<string, mixed> */
    public function run(ReportScope $s, string $from, string $to, bool $compare = false): array
    {
        [$from, $to] = [$this->date($from), $this->date($to)];
        $days = (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1;
        $prevTo = (new \DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d');
        $prevFrom = (new \DateTimeImmutable($from))->modify('-'.$days.' day')->format('Y-m-d');

        $rows = $this->lines($s)->where('t.report_group', 'IncomeStatement')->where('l.entry_date', '<=', $to)->where('l.entry_date', '>=', $compare ? $prevFrom : $from)
            ->groupBy('a.id', 'a.code', 'a.name', 'a.section', 'a.normal_balance')->orderBy('a.code')
            ->selectRaw('a.id, a.code, a.name, a.section, a.normal_balance,
                COALESCE(SUM(l.debit - l.credit) FILTER (WHERE l.entry_date >= ?), 0) AS cur,
                COALESCE(SUM(l.debit - l.credit) FILTER (WHERE l.entry_date BETWEEN ? AND ?), 0) AS prev', [$from, $prevFrom, $prevTo])->get();

        $sections = array_fill_keys(self::SECTIONS, ['accounts' => [], 'total' => 0, 'previous_total' => 0]);
        foreach ($rows as $r) {
            $cur = $this->natural($r->normal_balance, $this->cents($r->cur));
            $prev = $this->natural($r->normal_balance, $this->cents($r->prev));
            if ($cur === 0 && $prev === 0) {
                continue;
            }
            $sections[$r->section]['accounts'][] = ['account_id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'amount' => $cur, 'previous' => $prev];
            $sections[$r->section]['total'] += $cur;
            $sections[$r->section]['previous_total'] += $prev;
        }

        $calc = function (string $key) use ($sections) {
            $net = $sections['revenue'][$key] - $sections['contra_revenue'][$key];
            $gross = $net - $sections['cost_of_services'][$key];
            $operating = $gross - $sections['operating_expense'][$key];

            return ['net_revenue' => $net, 'gross_profit' => $gross, 'operating_profit' => $operating, 'net_profit' => $operating + $sections['other_income'][$key] - $sections['other_expense'][$key]];
        };

        $cur = $calc('total');
        $prev = $calc('previous_total');
        $out = [];
        foreach ($sections as $name => $sec) {
            $out[$name] = ['total' => $this->fmt($sec['total'])] + ($compare ? ['previous_total' => $this->fmt($sec['previous_total'])] : [])
                + ['accounts' => array_map(fn ($a) => ['account_id' => $a['account_id'], 'code' => $a['code'], 'name' => $a['name'], 'amount' => $this->fmt($a['amount'])] + ($compare ? ['previous' => $this->fmt($a['previous'])] : []), $sec['accounts'])];
        }

        return $this->withScope([
            'report' => 'income_statement', 'from' => $from, 'to' => $to, 'compare' => $compare ? ['from' => $prevFrom, 'to' => $prevTo] : null,
            'sections' => $out,
            'subtotals' => array_map(fn ($v) => $this->fmt($v), $cur) + ($compare ? ['previous' => array_map(fn ($v) => $this->fmt($v), $prev)] : []),
            'net_profit' => $this->fmt($cur['net_profit']),
        ], $s);
    }
}
