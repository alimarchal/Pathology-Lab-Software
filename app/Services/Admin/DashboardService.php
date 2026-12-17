<?php

namespace App\Services\Admin;

use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard read model. History comes from the small summary tables (daily_branch_stats / daily_department_stats); only the "right now"
 * counters read live tables, in ONE statement. Budget: 4 queries for a full owner view, fewer for restricted roles (asserted in tests).
 * Sections are included only when the user holds the permission that feeds them.
 */
class DashboardService
{
    /** @return array<string, mixed> */
    public function build(User $user, ?string $from, ?string $to, ?string $branchId, array $allowed): array
    {
        $tenant = app(CurrentTenant::class);
        $company = (string) $tenant->companyId();
        $branches = $tenant->accessibleBranchIds($user);
        $branchIds = $branchId !== null && in_array($branchId, $branches, true) ? [$branchId] : $branches;
        $can = fn (string $p) => in_array($p, $allowed, true);

        // "today" is the company's calendar day (the summary rows are cut in that timezone), not the server's UTC day
        $tz = (string) DB::table('companies')->where('id', $company)->value('timezone');
        $to = CarbonImmutable::parse($to ?? now($tz !== '' ? $tz : null)->toDateString())->startOfDay();
        $from = CarbonImmutable::parse($from ?? $to->subDays(29)->toDateString())->startOfDay();
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }
        if ($from->diffInDays($to) > 400) {
            $from = $to->subDays(400);
        }
        $span = (int) $from->diffInDays($to) + 1;
        $prevFrom = $from->subDays($span);

        $out = ['range' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $span], 'branch_id' => count($branchIds) === 1 ? $branchIds[0] : null, 'sections' => []];
        $seesOps = $can('orders.view');
        $seesMoney = $can('analytics.financial');

        // 1) per-day series for this and the previous period (one scan of a tiny table)
        if ($seesOps || $seesMoney) {
            $rows = DB::table('daily_branch_stats')->where('company_id', $company)->whereIn('branch_id', $branchIds)->whereBetween('stat_date', [$prevFrom->toDateString(), $to->toDateString()])
                ->groupBy('stat_date')->orderBy('stat_date')
                ->selectRaw('stat_date, sum(orders_count) as orders, sum(orders_cancelled) as cancelled, sum(tests_ordered) as tests, sum(reports_released) as reports, sum(critical_results) as criticals, sum(patients_registered) as patients, sum(net_amount) as net, sum(collected_amount) as collected, sum(discount_amount) as discount, sum(refunded_amount) as refunded')->get();

            $cur = $rows->filter(fn ($r) => $r->stat_date >= $from->toDateString());
            $prev = $rows->filter(fn ($r) => $r->stat_date < $from->toDateString());
            $sum = fn ($set, string $k) => (float) $set->sum($k);
            $byDay = $cur->keyBy('stat_date');
            $days = [];
            for ($d = $from; $d->lte($to); $d = $d->addDay()) {
                $r = $byDay->get($d->toDateString());
                $days[] = ['date' => $d->toDateString(), 'orders' => (int) ($r->orders ?? 0), 'net' => (float) ($r->net ?? 0), 'collected' => (float) ($r->collected ?? 0)];
            }

            $out['sections']['activity'] = [
                'orders' => $this->kpi($sum($cur, 'orders') - $sum($cur, 'cancelled'), $sum($prev, 'orders') - $sum($prev, 'cancelled')),
                'tests' => $this->kpi($sum($cur, 'tests'), $sum($prev, 'tests')),
                'patients' => $this->kpi($sum($cur, 'patients'), $sum($prev, 'patients')),
                'reports' => $this->kpi($sum($cur, 'reports'), $sum($prev, 'reports')),
                'critical' => $this->kpi($sum($cur, 'criticals'), $sum($prev, 'criticals')),
                'days' => $days,
            ];
            if (! $seesOps) {
                unset($out['sections']['activity']['orders'], $out['sections']['activity']['tests'], $out['sections']['activity']['patients'], $out['sections']['activity']['reports'], $out['sections']['activity']['critical']);
            }
            if ($seesMoney) {
                $out['sections']['revenue'] = ['net' => $this->kpi($sum($cur, 'net'), $sum($prev, 'net')), 'collected' => $this->kpi($sum($cur, 'collected'), $sum($prev, 'collected')),
                    'discount' => $this->kpi($sum($cur, 'discount'), $sum($prev, 'discount')), 'refunded' => $this->kpi($sum($cur, 'refunded'), $sum($prev, 'refunded'))];
            }
        }

        // 2) departments: workload, turnaround, revenue
        if ($can('results.view') || $seesMoney) {
            $depts = DB::table('daily_department_stats as s')->join('departments as d', 'd.id', '=', 's.department_id')->where('s.company_id', $company)->whereIn('s.branch_id', $branchIds)
                ->whereBetween('s.stat_date', [$from->toDateString(), $to->toDateString()])->groupBy('d.id', 'd.name', 'd.sort_order')->orderBy('d.sort_order')
                ->selectRaw('d.id, d.name, sum(s.items_ordered) as ordered, sum(s.items_approved) as approved, sum(s.revenue) as revenue, sum(s.tat_breaches) as breaches, sum(s.avg_tat_minutes * s.items_approved) / nullif(sum(case when s.avg_tat_minutes is not null then s.items_approved end), 0) as tat')->get();

            $out['sections']['departments'] = $depts->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'ordered' => (int) $r->ordered, 'approved' => (int) $r->approved, 'breaches' => (int) $r->breaches,
                'tat_minutes' => $r->tat === null ? null : (int) round((float) $r->tat)] + ($seesMoney ? ['revenue' => (float) $r->revenue] : []))->values()->all();
            $withTat = $depts->filter(fn ($r) => $r->tat !== null);
            $out['sections']['tat_minutes'] = $withTat->isEmpty() ? null : (int) round($withTat->sum(fn ($r) => (float) $r->tat * $r->approved) / max(1, $withTat->sum('approved')));
        }

        // 3) live counters in one statement
        $counters = [];
        if ($can('results.approve') || $can('results.verify') || $can('results.view')) {
            $counters['to_verify'] = "(select count(*) from order_items oi join orders o on o.id = oi.order_id where o.company_id = :c1 and o.branch_id = any(:b1::uuid[]) and oi.status = 'resulted')";
            $counters['to_approve'] = "(select count(*) from order_items oi join orders o on o.id = oi.order_id where o.company_id = :c2 and o.branch_id = any(:b2::uuid[]) and oi.status = 'verified')";
        }
        if ($can('results.notify_critical') || $can('results.approve')) {
            $counters['critical_calls'] = "(select count(*) from results r join order_items oi on oi.id = r.order_item_id join orders o on o.id = oi.order_id where o.company_id = :c3 and o.branch_id = any(:b3::uuid[]) and r.is_critical and r.critical_notified_at is null and r.status in ('entered','verified'))";
        }
        if ($can('invoices.view')) {
            $counters['dues_total'] = "(select coalesce(sum(i.balance),0) from invoices i where i.company_id = :c4 and i.branch_id = any(:b4::uuid[]) and i.status in ('issued','partially_paid'))";
            $counters['dues_overdue'] = "(select count(*) from invoices i where i.company_id = :c5 and i.branch_id = any(:b5::uuid[]) and i.status in ('issued','partially_paid') and i.due_date < current_date)";
        }
        if ($can('stock.view')) {
            $counters['low_stock'] = '(select count(*) from (select i.id from items i left join stock_batches sb on sb.item_id = i.id and sb.branch_id = any(:b6::uuid[]) and sb.is_quarantined = false and (sb.expiry_date is null or sb.expiry_date >= current_date) where i.company_id = :c6 and i.is_active and i.deleted_at is null group by i.id, i.reorder_level having coalesce(sum(sb.quantity_on_hand),0) <= i.reorder_level) x)';
            $counters['expiring'] = "(select count(*) from stock_batches sb where sb.company_id = :c7 and sb.branch_id = any(:b7::uuid[]) and sb.quantity_on_hand > 0 and sb.expiry_date is not null and sb.expiry_date <= current_date + interval '30 days')";
        }
        if ($can('qc.view')) {
            $counters['qc_attention'] = "(select count(*) from qc_runs q where q.company_id = :c8 and q.branch_id = any(:b8::uuid[]) and q.status in ('warning','fail') and q.reviewed_at is null)";
        }

        if ($counters !== []) {
            $pg = '{'.implode(',', $branchIds).'}';
            $select = collect($counters)->map(fn ($sql, $k) => "{$sql} as {$k}")->implode(', ');
            $bind = [];
            foreach (range(1, 8) as $n) {
                if (str_contains($select, ":c{$n}")) {
                    $bind["c{$n}"] = $company;
                }
                if (str_contains($select, ":b{$n}")) {
                    $bind["b{$n}"] = $pg;
                }
            }
            $row = (array) (DB::selectOne("select {$select}", $bind) ?? []);
            $out['sections']['live'] = collect($row)->map(fn ($v, $k) => $k === 'dues_total' ? (float) $v : (int) $v)->all();
        }

        // 4) top referrers by net revenue in the range (live, indexed by order date; limited to five)
        if ($seesMoney && $can('referrers.view')) {
            $out['sections']['referrers'] = DB::table('orders as o')->join('order_items as oi', 'oi.order_id', '=', 'o.id')->join('referrers as r', 'r.id', '=', 'o.referrer_id')
                ->where('o.company_id', $company)->whereIn('o.branch_id', $branchIds)->where('o.status', '<>', 'cancelled')->where('oi.status', '<>', 'cancelled')
                ->where('o.ordered_at', '>=', $from)->where('o.ordered_at', '<', $to->addDay())->groupBy('r.id', 'r.name')->orderByRaw('sum(oi.net_price) desc')->limit(5)
                ->selectRaw('r.id, r.name, count(distinct o.id) as orders, sum(oi.net_price) as revenue')->get()
                ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'orders' => (int) $r->orders, 'revenue' => (float) $r->revenue])->values()->all();
        }

        $out['can'] = ['operations' => $seesOps, 'money' => $seesMoney];

        return $out;
    }

    /** @return array{value: float, previous: float, delta_percent: ?float} */
    private function kpi(float $value, float $previous): array
    {
        return ['value' => $value, 'previous' => $previous, 'delta_percent' => $previous > 0 ? round(($value - $previous) / $previous * 100, 1) : null];
    }
}
