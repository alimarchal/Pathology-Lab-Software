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
                $days[] = ['date' => $d->toDateString(), 'orders' => (int) ($r->orders ?? 0), 'net' => (float) ($r->net ?? 0), 'collected' => (float) ($r->collected ?? 0), 'criticals' => (int) ($r->criticals ?? 0)];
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
            $counters['to_verify'] = "(select count(*) from order_items oi join orders o on o.id = oi.order_id and o.company_id = oi.company_id where o.company_id = :c1 and o.branch_id = any(:b1::uuid[]) and oi.status = 'resulted')";
            $counters['to_approve'] = "(select count(*) from order_items oi join orders o on o.id = oi.order_id and o.company_id = oi.company_id where o.company_id = :c2 and o.branch_id = any(:b2::uuid[]) and oi.status = 'verified')";
        }
        if ($can('results.notify_critical') || $can('results.approve')) {
            $counters['critical_calls'] = "(select count(*) from results r join order_items oi on oi.id = r.order_item_id and oi.company_id = r.company_id join orders o on o.id = oi.order_id and o.company_id = oi.company_id where o.company_id = :c3 and o.branch_id = any(:b3::uuid[]) and r.is_critical and r.critical_notified_at is null and r.status in ('entered','verified'))";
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

        // front desk and transfers: today in the COMPANY's calendar, never the server's
        $companyNow = CarbonImmutable::now($tz !== '' ? $tz : null);
        $extra = [];
        if ($can('appointments.view')) {
            $counters['appointments_today'] = "(select count(*) from appointments a where a.company_id = :c9 and a.branch_id = any(:b9::uuid[]) and a.appointment_date = :today1 and a.status <> 'cancelled')";
            $counters['no_shows_today'] = "(select count(*) from appointments a where a.company_id = :c10 and a.branch_id = any(:b10::uuid[]) and a.appointment_date = :today2 and a.status = 'no_show')";
            $counters['home_pending'] = "(select count(*) from appointments a where a.company_id = :c11 and a.branch_id = any(:b11::uuid[]) and a.appointment_date = :today3 and a.type = 'home_collection' and a.status in ('requested','confirmed','reminded','rescheduled','dispatched'))";
            $extra = ['today1' => $companyNow->toDateString(), 'today2' => $companyNow->toDateString(), 'today3' => $companyNow->toDateString()];
        }
        if ($can('samples.receive_transfer') || $can('samples.transfer')) {
            // tubes on the road to a branch of mine (to receive) and tubes I still have to hand over (requested, not yet dispatched)
            $counters['transfers_incoming'] = "(select count(*) from sample_transfers st where st.company_id = :c12 and st.to_branch_id = any(:b12::uuid[]) and st.status = 'in_transit')";
            $counters['transfers_outgoing'] = "(select count(*) from sample_transfers st where st.company_id = :c13 and st.from_branch_id = any(:b13::uuid[]) and st.status = 'requested')";
        }
        if ($seesOps) {
            // repeat-test info: today's lines that repeat a test the same patient already had inside that test's repeat window (information only)
            $counters['repeat_tests_today'] = '(select count(*) from order_items oi join orders o on o.id = oi.order_id and o.company_id = oi.company_id join tests t on t.id = oi.test_id where o.company_id = :c14 and o.branch_id = any(:b14::uuid[]) and o.ordered_at >= :since1::timestamptz'
                ." and o.status <> 'cancelled' and oi.status <> 'cancelled' and t.repeat_warning_days > 0 and exists (select 1 from order_items oi2 join orders o2 on o2.id = oi2.order_id where o2.company_id = o.company_id and o2.patient_id = o.patient_id and oi2.test_id = oi.test_id and o2.id <> o.id and o2.status <> 'cancelled' and oi2.status <> 'cancelled' and o2.ordered_at < o.ordered_at and o2.ordered_at >= o.ordered_at - make_interval(days => t.repeat_warning_days)))";
            $extra['since1'] = $companyNow->startOfDay()->toIso8601String();
        }

        if ($counters !== []) {
            $pg = '{'.implode(',', $branchIds).'}';
            $select = collect($counters)->map(fn ($sql, $k) => "{$sql} as {$k}")->implode(', ');
            $bind = [];
            foreach (range(1, 14) as $n) {
                if (preg_match("/:c{$n}\b/", $select) === 1) {
                    $bind["c{$n}"] = $company;
                }
                if (preg_match("/:b{$n}\b/", $select) === 1) {
                    $bind["b{$n}"] = $pg;
                }
            }
            $row = (array) (DB::selectOne("select {$select}", $bind + $extra) ?? []);
            $out['sections']['live'] = collect($row)->map(fn ($v, $k) => $k === 'dues_total' ? (float) $v : (int) $v)->all();
        }

        // 4) top referrers by net revenue in the range (live, indexed by order date; limited to five)
        if ($seesMoney && $can('referrers.view')) {
            // company_id on every join: (company_id, order_id) is the order_items index, without it the planner scans all order_items
            $out['sections']['referrers'] = DB::table('orders as o')->join('order_items as oi', fn ($j) => $j->on('oi.order_id', '=', 'o.id')->on('oi.company_id', '=', 'o.company_id'))->join('referrers as r', fn ($j) => $j->on('r.id', '=', 'o.referrer_id')->on('r.company_id', '=', 'o.company_id'))
                ->where('o.company_id', $company)->whereIn('o.branch_id', $branchIds)->where('o.status', '<>', 'cancelled')->where('oi.status', '<>', 'cancelled')
                ->where('o.ordered_at', '>=', $from)->where('o.ordered_at', '<', $to->addDay())->groupBy('r.id', 'r.name')->orderByRaw('sum(oi.net_price) desc')->limit(5)
                ->selectRaw('r.id, r.name, count(distinct o.id) as orders, sum(oi.net_price) as revenue')->get()
                ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'orders' => (int) $r->orders, 'revenue' => (float) $r->revenue])->values()->all();
        }

        // 5) added series: each is ONE aggregated, tenant-scoped statement, included only for the permission that feeds it
        $fromTs = $from->toDateString();
        $toExcl = $to->addDay()->toDateString();
        if ($seesMoney) {
            // payments by method: posted only (voids never count), refunds netted off per payment
            $mix = DB::table('payments as p')->forCompany($company)->whereIn('p.branch_id', $branchIds)->where('p.status', 'posted')->where('p.received_at', '>=', $fromTs)->where('p.received_at', '<', $toExcl)
                ->leftJoinSub(DB::table('refunds')->forCompany($company)->groupBy('payment_id')->selectRaw('payment_id, sum(amount) as refunded'), 'rf', 'rf.payment_id', '=', 'p.id')
                ->groupBy('p.method')->selectRaw('p.method, count(*) as n, sum(p.amount - coalesce(rf.refunded, 0)) as amount')->get();
            $out['sections']['payment_mix'] = $mix->map(fn ($r) => ['method' => $r->method, 'count' => (int) $r->n, 'amount' => (float) $r->amount])->filter(fn ($r) => $r['amount'] > 0)->sortByDesc('amount')->values()->all();
        }
        if ($seesOps) {
            // top tests: by lines ordered, revenue only for finance viewers
            $top = DB::table('order_items as oi')->join('orders as o', fn ($j) => $j->on('o.id', '=', 'oi.order_id')->on('o.company_id', '=', 'oi.company_id'))->join('tests as t', fn ($j) => $j->on('t.id', '=', 'oi.test_id')->on('t.company_id', '=', 'oi.company_id'))
                ->where('o.company_id', $company)->whereIn('o.branch_id', $branchIds)->where('o.status', '<>', 'cancelled')->where('oi.status', '<>', 'cancelled')->where('oi.item_type', 'test')
                ->where('o.ordered_at', '>=', $fromTs)->where('o.ordered_at', '<', $toExcl)->groupBy('t.id', 't.name')->orderByRaw('count(*) desc, sum(oi.net_price) desc')->limit(5)
                ->selectRaw('t.id, t.name, count(*) as n, sum(oi.net_price) as revenue')->get();
            $out['sections']['top_tests'] = $top->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'count' => (int) $r->n] + ($seesMoney ? ['revenue' => (float) $r->revenue] : []))->values()->all();

            // sample funnel: distinct stage events inside the period (collected/received tubes, resulted/approved lines, final reports)
            $b = '{'.implode(',', $branchIds).'}';
            $f = DB::selectOne(
                "select (select count(*) from samples s where s.company_id = :c1 and s.branch_id = any(:b1::uuid[]) and s.collected_at >= :f1 and s.collected_at < :t1) as collected,
                        (select count(*) from samples s where s.company_id = :c2 and s.branch_id = any(:b2::uuid[]) and s.received_at >= :f2 and s.received_at < :t2) as received,
                        (select count(distinct r.order_item_id) from results r join order_items oi on oi.id = r.order_item_id and oi.company_id = r.company_id join orders o on o.id = oi.order_id and o.company_id = oi.company_id where r.company_id = :c3 and o.branch_id = any(:b3::uuid[]) and r.entered_at >= :f3 and r.entered_at < :t3) as resulted,
                        (select count(distinct r.order_item_id) from results r join order_items oi on oi.id = r.order_item_id and oi.company_id = r.company_id join orders o on o.id = oi.order_id and o.company_id = oi.company_id where r.company_id = :c4 and o.branch_id = any(:b4::uuid[]) and r.approved_at >= :f4 and r.approved_at < :t4) as approved,
                        (select count(*) from reports rp join orders o on o.id = rp.order_id and o.company_id = rp.company_id where rp.company_id = :c5 and o.branch_id = any(:b5::uuid[]) and rp.status = 'final' and rp.signed_at >= :f5 and rp.signed_at < :t5) as released",
                collect(range(1, 5))->flatMap(fn ($n) => ["c{$n}" => $company, "b{$n}" => $b, "f{$n}" => $fromTs, "t{$n}" => $toExcl])->all(),
            );
            $out['sections']['funnel'] = ['collected' => (int) ($f->collected ?? 0), 'received' => (int) ($f->received ?? 0), 'resulted' => (int) ($f->resulted ?? 0), 'approved' => (int) ($f->approved ?? 0), 'released' => (int) ($f->released ?? 0)];
        }
        if ($can('results.view')) {
            // median hours from order to approval for lines approved in the period (no configured lab target exists, so the median stands alone)
            $med = DB::selectOne(
                'select percentile_cont(0.5) within group (order by extract(epoch from (a.approved_at - o.ordered_at)) / 3600.0) as median_h, count(*) as n
                 from (select r.order_item_id, r.company_id, max(r.approved_at) as approved_at from results r where r.company_id = :c and r.approved_at >= :f and r.approved_at < :t group by r.order_item_id, r.company_id) a
                 join order_items oi on oi.id = a.order_item_id and oi.company_id = a.company_id join orders o on o.id = oi.order_id and o.company_id = oi.company_id where o.branch_id = any(:b::uuid[])',
                ['c' => $company, 'f' => $fromTs, 't' => $toExcl, 'b' => '{'.implode(',', $branchIds).'}'],
            );
            $out['sections']['tat_median'] = ($med->n ?? 0) > 0 ? ['hours' => round((float) $med->median_h, 1), 'lines' => (int) $med->n, 'target_hours' => null] : null;
        }
        if (count($branches) > 1 && ($seesOps || $seesMoney)) {
            // branch comparison across every branch this person may see (ignores the single-branch filter on purpose)
            $cmp = DB::table('branches as br')->leftJoin('daily_branch_stats as s', fn ($j) => $j->on('s.branch_id', '=', 'br.id')->on('s.company_id', '=', 'br.company_id')->whereBetween('s.stat_date', [$from->toDateString(), $to->toDateString()]))
                ->where('br.company_id', $company)->whereIn('br.id', $branches)->groupBy('br.id', 'br.name')->orderBy('br.name')
                ->selectRaw('br.id, br.name, coalesce(sum(s.orders_count - s.orders_cancelled), 0) as orders, coalesce(sum(s.net_amount), 0) as net')->get();
            $out['sections']['branch_compare'] = $cmp->map(fn ($r) => ['id' => $r->id, 'name' => $r->name] + ($seesOps ? ['orders' => (int) $r->orders] : []) + ($seesMoney ? ['revenue' => (float) $r->net] : []))->values()->all();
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
