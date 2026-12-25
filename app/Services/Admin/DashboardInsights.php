<?php

namespace App\Services\Admin;

use App\Support\Database\Engine;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The extra dashboard charts, loaded only when somebody opens them: payment mix, top tests, sample journey, median turnaround and branch comparison.
 * Each is ONE aggregated, tenant-scoped statement and exists only for the permission that feeds it. Money leaves as numeric strings.
 */
class DashboardInsights
{
    /**
     * @param  list<string>  $branchIds  the branches being looked at
     * @param  list<string>  $allBranches  every branch this person may see (the comparison ignores the single-branch choice on purpose)
     * @param  list<string>  $allowed  effective permission names of the user
     * @param  array{from: string, to: string}  $range  calendar days of the lab, both included
     * @return array<string, mixed>
     */
    public function build(array $branchIds, array $allBranches, array $allowed, array $range): array
    {
        $company = (string) app(CurrentTenant::class)->companyId();
        $ops = in_array('orders.view', $allowed, true);
        $money = in_array('analytics.financial', $allowed, true);
        // the lab's own midnight, not the server's
        $tz = (string) (DB::table('companies')->where('id', $company)->value('timezone') ?: config('app.timezone'));
        $day = fn (string $d, int $add = 0) => CarbonImmutable::parse($d, $tz)->addDays($add)->toIso8601String();
        $from = $day($range['from']);
        $until = $day($range['to'], 1);

        $out = [];
        if ($money) {
            $out['payment_mix'] = $this->paymentMix($company, $branchIds, $from, $until);
        }
        if ($ops) {
            $out['top_tests'] = $this->topTests($company, $branchIds, $from, $until, $money);
            $out['funnel'] = $this->funnel($company, $branchIds, $from, $until);
        }
        if (in_array('results.view', $allowed, true)) {
            $out['tat_median'] = $this->medianTurnaround($company, $branchIds, $from, $until);
        }
        if (count($allBranches) > 1 && ($ops || $money)) {
            $out['branch_compare'] = $this->branches($company, $allBranches, $range, $ops, $money);
        }

        return $out;
    }

    /** Posted payments by method (voids never count), refunds taken off per payment. */
    private function paymentMix(string $company, array $branchIds, string $from, string $until): array
    {
        $refunds = DB::table('refunds')->forCompany($company)->groupBy('payment_id')->selectRaw('payment_id, sum(amount) as refunded');

        return DB::table('payments as p')->forCompany($company)->whereIn('p.branch_id', $branchIds)->where('p.status', 'posted')->where('p.received_at', '>=', $from)->where('p.received_at', '<', $until)
            ->leftJoinSub($refunds, 'rf', 'rf.payment_id', '=', 'p.id')
            ->groupBy('p.method')->havingRaw('sum(p.amount - coalesce(rf.refunded, 0)) > 0')->orderByRaw('sum(p.amount - coalesce(rf.refunded, 0)) desc')
            ->selectRaw('p.method, count(*) as n, sum(p.amount - coalesce(rf.refunded, 0)) as amount')->get()
            ->map(fn ($r) => ['method' => $r->method, 'count' => (int) $r->n, 'amount' => (string) $r->amount])->all();
    }

    /** The five tests ordered most; revenue only for finance viewers. */
    private function topTests(string $company, array $branchIds, string $from, string $until, bool $money): array
    {
        return DB::table('order_items as oi')->join('orders as o', fn ($j) => $j->on('o.id', '=', 'oi.order_id')->on('o.company_id', '=', 'oi.company_id'))
            ->join('tests as t', fn ($j) => $j->on('t.id', '=', 'oi.test_id')->on('t.company_id', '=', 'oi.company_id'))
            ->where('o.company_id', $company)->whereIn('o.branch_id', $branchIds)->where('o.status', '<>', 'cancelled')->where('oi.status', '<>', 'cancelled')->where('oi.item_type', 'test')
            ->where('o.ordered_at', '>=', $from)->where('o.ordered_at', '<', $until)
            ->groupBy('t.id', 't.name')->orderByRaw('count(*) desc, sum(oi.net_price) desc, t.name')->limit(5)
            ->selectRaw('t.id, t.name, count(*) as n, sum(oi.net_price) as revenue')->get()
            ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'count' => (int) $r->n] + ($money ? ['revenue' => (string) $r->revenue] : []))->all();
    }

    /** What reached each stage inside the period: tubes collected and received, lines resulted and approved, reports signed. */
    private function funnel(string $company, array $branchIds, string $from, string $until): array
    {
        $lines = fn (string $col, int $n) => "(select count(distinct r.order_item_id) from results r join order_items oi on oi.id = r.order_item_id and oi.company_id = r.company_id
            join orders o on o.id = oi.order_id and o.company_id = oi.company_id where r.company_id = :c{$n} and o.branch_id = any(:b{$n}::uuid[]) and r.{$col} >= :f{$n} and r.{$col} < :t{$n})";
        $tubes = fn (string $col, int $n) => "(select count(*) from samples s where s.company_id = :c{$n} and s.branch_id = any(:b{$n}::uuid[]) and s.{$col} >= :f{$n} and s.{$col} < :t{$n})";
        $row = DB::selectOne(
            'select '.$tubes('collected_at', 1).' as collected, '.$tubes('received_at', 2).' as received, '.$lines('entered_at', 3).' as resulted, '.$lines('approved_at', 4)." as approved,
                (select count(*) from reports rp join orders o on o.id = rp.order_id and o.company_id = rp.company_id where rp.company_id = :c5 and o.branch_id = any(:b5::uuid[])
                    and rp.status = 'final' and rp.signed_at >= :f5 and rp.signed_at < :t5) as released",
            collect(range(1, 5))->flatMap(fn ($n) => ["c{$n}" => $company, "b{$n}" => $this->uuids($branchIds), "f{$n}" => $from, "t{$n}" => $until])->all(),
        );

        return collect(['collected', 'received', 'resulted', 'approved', 'released'])->mapWithKeys(fn ($k) => [$k => (int) $row->{$k}])->all();
    }

    /** Median hours from order to approval, for the lines approved in the period. */
    private function medianTurnaround(string $company, array $branchIds, string $from, string $until): ?array
    {
        $hours = 'extract(epoch from (a.approved_at - o.ordered_at)) / 3600.0';
        $row = DB::selectOne(
            'select '.(Engine::isMariaDb() ? "median({$hours}) over () as median_h, count(*) over () as n" : "percentile_cont(0.5) within group (order by {$hours}) as median_h, count(*) as n").'
             from (select r.order_item_id, r.company_id, max(r.approved_at) as approved_at from results r where r.company_id = :c and r.approved_at >= :f and r.approved_at < :t group by r.order_item_id, r.company_id) a
             join order_items oi on oi.id = a.order_item_id and oi.company_id = a.company_id join orders o on o.id = oi.order_id and o.company_id = oi.company_id where o.branch_id = any(:b::uuid[])',
            ['c' => $company, 'f' => $from, 't' => $until, 'b' => $this->uuids($branchIds)],
        );

        return $row !== null && (int) $row->n > 0 ? ['hours' => round((float) $row->median_h, 1), 'lines' => (int) $row->n] : null;
    }

    private function branches(string $company, array $branchIds, array $range, bool $ops, bool $money): array
    {
        return DB::table('branches as br')->leftJoin('daily_branch_stats as s', fn ($j) => $j->on('s.branch_id', '=', 'br.id')->on('s.company_id', '=', 'br.company_id')->whereBetween('s.stat_date', [$range['from'], $range['to']]))
            ->where('br.company_id', $company)->whereIn('br.id', $branchIds)->groupBy('br.id', 'br.name')->orderBy('br.name')
            ->selectRaw('br.id, br.name, coalesce(sum(s.orders_count - s.orders_cancelled), 0) as orders, coalesce(sum(s.net_amount), 0) as net')->get()
            ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name] + ($ops ? ['orders' => (int) $r->orders] : []) + ($money ? ['revenue' => (string) $r->net] : []))->all();
    }

    /** @param  list<string>  $ids */
    private function uuids(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
