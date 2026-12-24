<?php

namespace App\Services\Admin;

use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard read model. History comes from the small summary table (daily_branch_stats); the "right now" counters are ONE statement and only
 * the counters behind this user's tiles and attention line are in it (DashboardTiles). Two short lists close the page. Budget: 6 queries for a full
 * owner view including the company timezone (asserted in tests). A section exists only when the user holds the permission that feeds it.
 * Money leaves this class as numeric strings.
 */
class DashboardService
{
    private const LIST_ROWS = 6;

    public function __construct(private readonly DashboardTiles $tiles) {}

    /**
     * @param  list<string>  $allowed  effective permission names of the user
     * @return array<string, mixed>
     */
    public function build(User $user, ?string $from, ?string $to, ?string $branchId, array $allowed): array
    {
        $tenant = app(CurrentTenant::class);
        $company = (string) $tenant->companyId();
        $branches = $tenant->accessibleBranchIds($user);
        $branchIds = $branchId !== null && in_array($branchId, $branches, true) ? [$branchId] : $branches;
        $can = fn (string ...$p) => array_intersect($p, $allowed) !== [];

        // "today" is the company's calendar day (the summary rows are cut in that timezone), not the server's UTC day
        $tz = (string) DB::table('companies')->where('id', $company)->value('timezone');
        $now = CarbonImmutable::now($tz !== '' ? $tz : null);
        $to = CarbonImmutable::parse($to ?? $now->toDateString())->startOfDay();
        $from = CarbonImmutable::parse($from ?? $to->subDays(29)->toDateString())->startOfDay();
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }
        if ($from->diffInDays($to) > 400) {
            $from = $to->subDays(400);
        }

        $seesOps = $can('orders.view');
        $seesMoney = $can('analytics.financial');
        $sections = $seesOps || $seesMoney ? $this->history($company, $branchIds, $from, $to, $seesOps, $seesMoney) : [];

        $picked = $this->tiles->pick($allowed);
        $live = $this->tiles->count($picked, $company, $branchIds, $now);
        if ($live !== []) {
            $sections['live'] = $live;
        }

        $lists = [];
        if ($seesOps) {
            $lists['orders'] = $this->latestOrders($company, $branchIds);
        }
        $stage = $can('results.approve', 'imaging.approve') ? 'to_approve' : ($can('results.verify', 'imaging.verify') ? 'to_verify' : null);
        if ($stage !== null) {
            $lists['approvals'] = ['stage' => $stage, 'rows' => $this->waiting($company, $branchIds, $stage === 'to_approve' ? 'verified' : 'resulted')];
        }

        return [
            'today' => $now->toDateString(),
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => (int) $from->diffInDays($to) + 1],
            'branch_id' => count($branchIds) === 1 ? $branchIds[0] : null,
            'tiles' => $this->tiles->present($picked['tiles'], $live, $allowed, $now),
            'attention' => array_values(array_filter($this->tiles->present($picked['attention'], $live, $allowed, $now), fn (array $t) => (int) $t['value'] > 0)),
            'sections' => $sections,
            'lists' => $lists,
            'can' => ['operations' => $seesOps, 'money' => $seesMoney],
        ];
    }

    /**
     * Chart series: every day of the range and the last 12 months, from one scan of the summary table; totals are compared with the period before.
     * Billed and collected amounts are added only for `analytics.financial`.
     *
     * @param  list<string>  $branchIds
     * @return array<string, mixed>
     */
    private function history(string $company, array $branchIds, CarbonImmutable $from, CarbonImmutable $to, bool $ops, bool $money): array
    {
        $prevFrom = $from->subDays((int) $from->diffInDays($to) + 1);
        $firstMonth = $to->startOfMonth()->subMonths(11);

        $rows = DB::table('daily_branch_stats')->where('company_id', $company)->whereIn('branch_id', $branchIds)
            ->whereBetween('stat_date', [$prevFrom->min($firstMonth)->toDateString(), $to->toDateString()])->groupBy('stat_date')->orderBy('stat_date')
            ->selectRaw('stat_date, sum(orders_count) - sum(orders_cancelled) as orders, sum(net_amount) as net, sum(collected_amount) as collected')->get();

        $between = fn (CarbonImmutable $a, CarbonImmutable $b) => $rows->filter(fn ($r) => $r->stat_date >= $a->toDateString() && $r->stat_date <= $b->toDateString());
        $point = fn (Collection $set) => ($ops ? ['orders' => (int) $set->sum('orders')] : []) + ($money ? ['net' => $this->sum($set, 'net'), 'collected' => $this->sum($set, 'collected')] : []);

        $byDay = $rows->groupBy('stat_date');
        $days = [];
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $days[] = ['date' => $d->toDateString()] + $point($byDay->get($d->toDateString(), collect()));
        }
        $byMonth = $rows->groupBy(fn ($r) => substr((string) $r->stat_date, 0, 7));
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $m = $firstMonth->addMonths($i);
            $months[] = ['date' => $m->toDateString()] + $point($byMonth->get($m->format('Y-m'), collect()));
        }

        $cur = $between($from, $to);
        $prev = $between($prevFrom, $from->subDay());
        $out = ['activity' => ['days' => $days, 'months' => $months]];
        if ($ops) {
            $out['activity']['orders'] = ['value' => (int) $cur->sum('orders'), 'delta_percent' => $this->delta((float) $cur->sum('orders'), (float) $prev->sum('orders'))];
        }
        if ($money) {
            foreach (['net', 'collected'] as $k) {
                $out['revenue'][$k] = ['value' => $this->sum($cur, $k), 'delta_percent' => $this->delta((float) $this->sum($cur, $k), (float) $this->sum($prev, $k))];
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $branchIds
     * @return list<array<string, mixed>>
     */
    private function latestOrders(string $company, array $branchIds): array
    {
        return DB::table('orders as o')->join('patients as p', fn ($j) => $j->on('p.company_id', '=', 'o.company_id')->on('p.id', '=', 'o.patient_id'))
            ->where('o.company_id', $company)->whereIn('o.branch_id', $branchIds)->orderByDesc('o.ordered_at')->limit(self::LIST_ROWS)
            ->get(['o.id', 'o.order_no', 'o.status', 'o.ordered_at', 'p.name as patient'])
            ->map(fn ($r) => ['id' => $r->id, 'order_no' => $r->order_no, 'patient' => $r->patient, 'status' => $r->status, 'at' => CarbonImmutable::parse($r->ordered_at)->toIso8601String()])->all();
    }

    /**
     * Test lines waiting for this user's step, the most urgent (earliest due) first: the top of the approval queue.
     *
     * @param  list<string>  $branchIds
     * @return list<array<string, mixed>>
     */
    private function waiting(string $company, array $branchIds, string $status): array
    {
        return DB::table('order_items as oi')->join('orders as o', fn ($j) => $j->on('o.company_id', '=', 'oi.company_id')->on('o.id', '=', 'oi.order_id'))
            ->join('patients as p', fn ($j) => $j->on('p.company_id', '=', 'o.company_id')->on('p.id', '=', 'o.patient_id'))
            ->join('tests as t', fn ($j) => $j->on('t.company_id', '=', 'oi.company_id')->on('t.id', '=', 'oi.test_id'))
            ->where('oi.company_id', $company)->where('oi.status', $status)->where('oi.item_type', 'test')->whereIn('o.branch_id', $branchIds)->where('o.status', '<>', 'cancelled')
            ->orderBy('oi.tat_due_at')->limit(self::LIST_ROWS)
            ->get(['oi.id', 'oi.order_id', 'oi.tat_due_at', 'o.order_no', 't.name as test', 't.kind', 'p.name as patient'])
            ->map(fn ($r) => ['id' => $r->id, 'order_id' => $r->order_id, 'kind' => $r->kind, 'order_no' => $r->order_no, 'patient' => $r->patient, 'test' => $r->test,
                'due_at' => $r->tat_due_at === null ? null : CarbonImmutable::parse($r->tat_due_at)->toIso8601String()])->all();
    }

    /** @param  Collection<int, object>  $set */
    private function sum(Collection $set, string $key): string
    {
        return $set->reduce(fn (string $carry, object $r) => bcadd($carry, (string) $r->{$key}, 2), '0.00');
    }

    private function delta(float $value, float $previous): ?float
    {
        return $previous > 0 ? round(($value - $previous) / $previous * 100, 1) : null;
    }
}
