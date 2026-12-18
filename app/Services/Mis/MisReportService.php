<?php

namespace App\Services\Mis;

use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Runs the MIS reports (see MisCatalog). Every query is one set-based statement on the base tables, always filtered by company_id AND the branches
 * the user may see (raw queries bypass the model scopes, so both filters are written here, in one place). Revenue, volume and TAT reports read
 * the daily summary tables for closed days they cover and the live tables for the rest (today, days not yet refreshed): `source` tells which.
 */
class MisReportService
{
    public const SCREEN_ROWS = 1000;

    public const EXPORT_ROWS = 20000;

    public const MAX_DAYS = 400;

    /** true when a live query (outside the summarised days) returned figures during the current run */
    private bool $liveHit = false;

    public function __construct(private readonly CurrentTenant $tenant) {}

    // ---- access --------------------------------------------------------------------------------------------------------------------------

    /** @return array<string, array<string, mixed>> the reports this user may open, keyed by report key */
    public function available(User $user): array
    {
        return array_filter(MisCatalog::all(), fn ($d) => $this->allowed($user, $d));
    }

    /** @param  array<string, mixed>  $def */
    public function allowed(User $user, array $def): bool
    {
        $ops = $user->can('reports.view') || $user->can('analytics.view');

        return $ops && ($def['perm'] !== 'money' || $user->can('analytics.financial')) && (! isset($def['extra']) || $user->can($def['extra']));
    }

    /** Branch ids this user may report on: the whole company for owners / platform admin, else their branches. @return list<string> */
    public function allowedBranches(User $user, string $company): array
    {
        if ($user->company_id === null || $user->can('branches.view_all')) {
            return DB::table('branches')->where('company_id', $company)->pluck('id')->all();
        }

        return $this->tenant->accessibleBranchIds($user);
    }

    // ---- filters -------------------------------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function filters(User $user, string $company, array $in): array
    {
        $tz = (string) (DB::table('companies')->where('id', $company)->value('timezone') ?: 'UTC');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $to = ! empty($in['to']) ? CarbonImmutable::parse((string) $in['to'], $tz)->startOfDay() : $today;
        $from = ! empty($in['from']) ? CarbonImmutable::parse((string) $in['from'], $tz)->startOfDay() : $to->subDays(29);

        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        if ($from->diffInDays($to) > self::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => 'Choose a period of at most '.self::MAX_DAYS.' days.']);
        }

        $allowed = $this->allowedBranches($user, $company);
        $asked = array_values(array_filter(array_map('trim', is_array($in['branch_ids'] ?? null) ? $in['branch_ids'] : explode(',', (string) ($in['branch_ids'] ?? '')))));
        $branches = $asked === [] ? $allowed : array_values(array_intersect($asked, $allowed));

        if ($asked !== [] && $branches === []) {
            throw ValidationException::withMessages(['branch_ids' => 'You do not have access to that branch.']);
        }

        return [
            'company' => $company, 'tz' => $tz, 'today' => $today, 'from' => $from, 'to' => $to,
            'lo' => $from->utc()->toDateTimeString(), 'hi' => $to->addDay()->utc()->toDateTimeString(),
            'branches' => $branches === [] ? ['00000000-0000-0000-0000-000000000000'] : $branches, 'all_branches' => count($branches) === count($allowed),
            'department_id' => ! empty($in['department_id']) ? (string) $in['department_id'] : null,
            'party' => in_array($in['party'] ?? 'all', ['patient', 'corporate'], true) ? $in['party'] : 'all',
            'overdue' => filter_var($in['overdue'] ?? false, FILTER_VALIDATE_BOOLEAN), 'live' => filter_var($in['live'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'days' => max(1, min(365, (int) ($in['days'] ?? 60))),
        ];
    }

    // ---- run -----------------------------------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $f
     * @return array{key: string, rows: list<array<string, mixed>>, totals: array<string, mixed>, truncated: bool, source: string, covered: ?array<string, string>, refreshed_at: ?string, breakdown: list<array<string, mixed>>}
     */
    public function run(string $key, array $f, int $limit = self::SCREEN_ROWS): array
    {
        $method = 'r'.str_replace(' ', '', ucwords(str_replace('-', ' ', $key)));
        abort_unless(isset(MisCatalog::all()[$key]) && method_exists($this, $method), 404);
        $this->liveHit = false;

        $out = $this->{$method}($f, $limit) + ['truncated' => false, 'source' => 'live', 'covered' => null, 'refreshed_at' => null, 'breakdown' => [], 'totals' => null];
        $def = MisCatalog::all()[$key];
        $out['totals'] ??= $this->sumTotals($def['columns'], $out['rows']);

        return ['key' => $key] + $out;
    }

    /** @param  list<array<string, mixed>>  $columns */
    private function sumTotals(array $columns, array $rows): array
    {
        $t = [];

        foreach ($columns as $c) {
            if ($c['sum']) {
                $t[$c['key']] = $c['type'] === 'money' ? array_reduce($rows, fn ($s, $r) => bcadd($s, (string) ($r[$c['key']] ?? '0'), 2), '0.00') : array_sum(array_column($rows, $c['key']));
            }
        }

        return $t;
    }

    // ---- shared pieces ---------------------------------------------------------------------------------------------------------------------

    private function ph(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '?'));
    }

    private function m(mixed $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }

    /** @return array<string, string> */
    private function userNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? [] : DB::table('users')->forCompany()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    /** @return array<string, string> */
    private function branchNames(string $company): array
    {
        return DB::table('branches')->where('company_id', $company)->pluck('name', 'id')->all();
    }

    private function pct(int|float $part, int|float $whole): string
    {
        return $whole > 0 ? number_format($part * 100 / $whole, 1, '.', '') : '0.0';
    }

    /**
     * Summary coverage: the closed days (before today) between the first and last refreshed day of the company's summary rows, clipped to the window.
     * Returns [coveredFrom, coveredTo, liveRanges[[lo,hi]...], refreshedAt] or null (no summary or "live" requested): everything is read live.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable, live: list<array{0: string, 1: string}>, refreshed_at: ?string}|null
     */
    private function coverage(array $f, string $table): ?array
    {
        if ($f['live']) {
            return null;
        }

        $r = DB::table($table)->where('company_id', $f['company'])->whereBetween('stat_date', [$f['from']->toDateString(), $f['to']->toDateString()])
            ->selectRaw('min(stat_date) as mn, max(stat_date) as mx, max(refreshed_at) as rf')->first();

        // the company-wide first/last refreshed day (not just inside the window) decides which days the summary vouches for
        $bounds = DB::table($table)->where('company_id', $f['company'])->selectRaw('min(stat_date) as mn, max(stat_date) as mx')->first();

        if ($r === null || $r->mn === null || $bounds->mn === null) {
            return null;
        }

        $from = CarbonImmutable::parse($bounds->mn, $f['tz'])->max($f['from']);
        $to = CarbonImmutable::parse($bounds->mx, $f['tz'])->min($f['to'])->min($f['today']->subDay());

        if ($from->gt($to)) {
            return null;
        }

        $live = [];

        if ($from->gt($f['from'])) {
            $live[] = [$f['from']->utc()->toDateTimeString(), $from->utc()->toDateTimeString()];
        }

        if ($to->lt($f['to'])) {
            $live[] = [$to->addDay()->utc()->toDateTimeString(), $f['hi']];
        }

        return ['from' => $from, 'to' => $to, 'live' => $live, 'refreshed_at' => $r->rf];
    }

    /** summary = every closed day came from the summary table (days after the last summarised one that held no activity at all do not make it "mixed"). */
    private function sourceOf(?array $cov, array $f): string
    {
        return $cov === null ? 'live' : ($this->liveHit ? 'mixed' : 'summary');
    }

    private function covered(?array $cov): ?array
    {
        return $cov === null ? null : ['from' => $cov['from']->toDateString(), 'to' => $cov['to']->toDateString()];
    }

    /**
     * Branch x day figures, summary rows for covered days plus live rows for the rest. Same definitions as DailyStatsRefresher.
     *
     * @return list<array<string, mixed>> branch_id, d, orders, cancelled, patients, tests, reports, critical, invoices, gross, discount, collected, refunded
     */
    private function branchDays(array $f, ?array $cov): array
    {
        $rows = [];

        if ($cov !== null) {
            foreach (DB::table('daily_branch_stats')->where('company_id', $f['company'])->whereIn('branch_id', $f['branches'])->whereBetween('stat_date', [$cov['from']->toDateString(), $cov['to']->toDateString()])->get() as $r) {
                $rows[] = ['branch_id' => $r->branch_id, 'd' => (string) $r->stat_date, 'orders' => (int) $r->orders_count - (int) $r->orders_cancelled, 'cancelled' => (int) $r->orders_cancelled, 'patients' => (int) $r->patients_registered, 'tests' => (int) $r->tests_ordered,
                    'reports' => (int) $r->reports_released, 'critical' => (int) $r->critical_results, 'invoices' => (int) $r->invoices_issued, 'gross' => (string) $r->gross_amount, 'discount' => (string) $r->discount_amount, 'collected' => (string) $r->collected_amount, 'refunded' => (string) $r->refunded_amount];
            }
        }

        foreach ($cov === null ? [[$f['lo'], $f['hi']]] : $cov['live'] as [$lo, $hi]) {
            $live = $this->liveBranchDays($f, $lo, $hi);
            $this->liveHit = $this->liveHit || $live !== [];
            $rows = array_merge($rows, $live);
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function liveBranchDays(array $f, string $lo, string $hi): array
    {
        $b = $f['branches'];
        $in = $this->ph($b);
        $tz = $f['tz'];
        $c = $f['company'];
        $sql = <<<SQL
WITH src AS (
    SELECT o.branch_id, (o.ordered_at AT TIME ZONE ?)::date AS d, (o.status <> 'cancelled')::int AS orders, (o.status = 'cancelled')::int AS cancelled, 0 AS patients, 0 AS tests, 0 AS reports, 0 AS critical, 0 AS invoices, 0::numeric AS gross, 0::numeric AS discount, 0::numeric AS collected, 0::numeric AS refunded
    FROM orders o WHERE o.company_id = ? AND o.ordered_at >= ? AND o.ordered_at < ? AND o.branch_id IN ($in)
  UNION ALL
    SELECT p.registered_branch_id, (p.created_at AT TIME ZONE ?)::date, 0,0,1,0,0,0,0, 0,0,0,0
    FROM patients p WHERE p.company_id = ? AND p.created_at >= ? AND p.created_at < ? AND p.deleted_at IS NULL AND p.registered_branch_id IN ($in)
  UNION ALL
    SELECT o.branch_id, (o.ordered_at AT TIME ZONE ?)::date, 0,0,0,1,0,0,0, 0,0,0,0
    FROM order_items oi JOIN orders o ON o.id = oi.order_id
    WHERE o.company_id = ? AND o.ordered_at >= ? AND o.ordered_at < ? AND o.branch_id IN ($in) AND oi.status <> 'cancelled' AND oi.item_type = 'test'
  UNION ALL
    SELECT o.branch_id, (rp.generated_at AT TIME ZONE ?)::date, 0,0,0,0,1,0,0, 0,0,0,0
    FROM reports rp JOIN orders o ON o.id = rp.order_id
    WHERE rp.company_id = ? AND rp.status = 'final' AND rp.generated_at >= ? AND rp.generated_at < ? AND o.branch_id IN ($in)
  UNION ALL
    SELECT o.branch_id, (r.entered_at AT TIME ZONE ?)::date, 0,0,0,0,0,1,0, 0,0,0,0
    FROM results r JOIN order_items oi ON oi.id = r.order_item_id JOIN orders o ON o.id = oi.order_id
    WHERE r.company_id = ? AND r.is_critical AND r.entered_at >= ? AND r.entered_at < ? AND o.branch_id IN ($in)
  UNION ALL
    SELECT i.branch_id, (i.issued_at AT TIME ZONE ?)::date, 0,0,0,0,0,0,1, i.subtotal, i.discount_total, 0,0
    FROM invoices i WHERE i.company_id = ? AND i.status NOT IN ('draft','void') AND i.issued_at >= ? AND i.issued_at < ? AND i.branch_id IN ($in)
  UNION ALL
    SELECT pm.branch_id, (pm.received_at AT TIME ZONE ?)::date, 0,0,0,0,0,0,0, 0,0, pm.amount, 0
    FROM payments pm WHERE pm.company_id = ? AND pm.status = 'posted' AND pm.received_at >= ? AND pm.received_at < ? AND pm.branch_id IN ($in)
  UNION ALL
    SELECT rf.branch_id, (rf.refunded_at AT TIME ZONE ?)::date, 0,0,0,0,0,0,0, 0,0,0, rf.amount
    FROM refunds rf WHERE rf.company_id = ? AND rf.refunded_at >= ? AND rf.refunded_at < ? AND rf.branch_id IN ($in)
)
SELECT branch_id, d::text AS d, sum(orders) AS orders, sum(cancelled) AS cancelled, sum(patients) AS patients, sum(tests) AS tests, sum(reports) AS reports, sum(critical) AS critical,
       sum(invoices) AS invoices, sum(gross) AS gross, sum(discount) AS discount, sum(collected) AS collected, sum(refunded) AS refunded
FROM src GROUP BY branch_id, d
SQL;
        $bind = [];

        for ($n = 0; $n < 8; $n++) {
            array_push($bind, $tz, $c, $lo, $hi, ...$b);
        }

        return array_map(fn ($r) => ['branch_id' => $r->branch_id, 'd' => $r->d, 'orders' => (int) $r->orders, 'cancelled' => (int) $r->cancelled, 'patients' => (int) $r->patients, 'tests' => (int) $r->tests, 'reports' => (int) $r->reports,
            'critical' => (int) $r->critical, 'invoices' => (int) $r->invoices, 'gross' => (string) $r->gross, 'discount' => (string) $r->discount, 'collected' => (string) $r->collected, 'refunded' => (string) $r->refunded], DB::select($sql, $bind));
    }

    /**
     * Department x day figures (cohort = day the order was placed), summary + live, same definitions as the refresher.
     *
     * @return list<array<string, mixed>> department_id, items, approved, avg_tat, breaches, revenue
     */
    private function deptDays(array $f, ?array $cov): array
    {
        $rows = [];

        if ($cov !== null) {
            $q = DB::table('daily_department_stats')->where('company_id', $f['company'])->whereIn('branch_id', $f['branches'])->whereBetween('stat_date', [$cov['from']->toDateString(), $cov['to']->toDateString()]);
            $f['department_id'] && $q->where('department_id', $f['department_id']);

            foreach ($q->get() as $r) {
                $rows[] = ['department_id' => $r->department_id, 'items' => (int) $r->items_ordered, 'approved' => (int) $r->items_approved, 'avg_tat' => $r->avg_tat_minutes === null ? null : (float) $r->avg_tat_minutes, 'breaches' => (int) $r->tat_breaches, 'revenue' => (string) $r->revenue];
            }
        }

        foreach ($cov === null ? [[$f['lo'], $f['hi']]] : $cov['live'] as [$lo, $hi]) {
            $in = $this->ph($f['branches']);
            $dept = $f['department_id'] ? ' AND t.department_id = ?' : '';
            $sql = <<<SQL
SELECT t.department_id, count(*) AS items, count(*) FILTER (WHERE oi.status = 'approved') AS approved,
       round((avg(GREATEST(extract(epoch FROM (rel.released_at - o.ordered_at)) / 60.0, 0)) FILTER (WHERE rel.released_at IS NOT NULL))::numeric, 1) AS avg_tat,
       count(*) FILTER (WHERE oi.tat_due_at IS NOT NULL AND COALESCE(rel.released_at, now()) > oi.tat_due_at) AS breaches, COALESCE(sum(oi.net_price), 0) AS revenue
FROM order_items oi JOIN orders o ON o.id = oi.order_id JOIN tests t ON t.id = oi.test_id
LEFT JOIN LATERAL (SELECT max(r.approved_at) AS released_at FROM results r WHERE r.order_item_id = oi.id AND r.status IN ('approved','amended')) rel ON true
WHERE o.company_id = ? AND o.ordered_at >= ? AND o.ordered_at < ? AND o.branch_id IN ($in) AND oi.status <> 'cancelled' AND oi.item_type = 'test'{$dept}
GROUP BY t.department_id
SQL;
            $liveRows = DB::select($sql, array_merge([$f['company'], $lo, $hi], $f['branches'], $f['department_id'] ? [$f['department_id']] : []));
            $this->liveHit = $this->liveHit || $liveRows !== [];

            foreach ($liveRows as $r) {
                $rows[] = ['department_id' => $r->department_id, 'items' => (int) $r->items, 'approved' => (int) $r->approved, 'avg_tat' => $r->avg_tat === null ? null : (float) $r->avg_tat, 'breaches' => (int) $r->breaches, 'revenue' => (string) $r->revenue];
            }
        }

        return $rows;
    }

    // ---- money ---------------------------------------------------------------------------------------------------------------------------

    private function rDailyCollection(array $f, int $limit): array
    {
        $in = $this->ph($f['branches']);
        $pay = DB::select("SELECT (p.received_at AT TIME ZONE ?)::date::text AS d, p.received_by AS u, p.method, sum(p.amount) AS amt FROM payments p
            WHERE p.company_id = ? AND p.status = 'posted' AND p.received_at >= ? AND p.received_at < ? AND p.branch_id IN ($in) GROUP BY 1, 2, 3", array_merge([$f['tz'], $f['company'], $f['lo'], $f['hi']], $f['branches']));
        $ref = DB::select("SELECT (r.refunded_at AT TIME ZONE ?)::date::text AS d, r.created_by AS u, sum(r.amount) AS amt FROM refunds r
            WHERE r.company_id = ? AND r.refunded_at >= ? AND r.refunded_at < ? AND r.branch_id IN ($in) GROUP BY 1, 2", array_merge([$f['tz'], $f['company'], $f['lo'], $f['hi']], $f['branches']));

        $grid = [];
        $blank = ['cash' => '0.00', 'card' => '0.00', 'bank_transfer' => '0.00', 'cheque' => '0.00', 'wallet' => '0.00', 'online' => '0.00', 'collected' => '0.00', 'refunded' => '0.00'];

        foreach ($pay as $r) {
            $k = $r->d.'|'.$r->u;
            $grid[$k] ??= ['day' => $r->d, 'u' => $r->u] + $blank;
            $grid[$k][$r->method] = bcadd($grid[$k][$r->method] ?? '0.00', $this->m($r->amt), 2);
            $grid[$k]['collected'] = bcadd($grid[$k]['collected'], $this->m($r->amt), 2);
        }

        foreach ($ref as $r) {
            $k = $r->d.'|'.$r->u;
            $grid[$k] ??= ['day' => $r->d, 'u' => $r->u] + $blank;
            $grid[$k]['refunded'] = bcadd($grid[$k]['refunded'], $this->m($r->amt), 2);
        }

        $names = $this->userNames(array_column($grid, 'u'));
        $rows = [];

        foreach ($grid as $g) {
            $rows[] = ['day' => $g['day'], 'cashier' => $names[$g['u']] ?? '—'] + array_diff_key($g, ['day' => 1, 'u' => 1]) + ['net' => bcsub($g['collected'], $g['refunded'], 2)];
        }

        usort($rows, fn ($a, $b) => [$b['day'], $a['cashier']] <=> [$a['day'], $b['cashier']]);

        return ['rows' => $rows];
    }

    private function rShiftReconciliation(array $f, int $limit): array
    {
        $in = $this->ph($f['branches']);
        $rows = DB::select("SELECT s.id, s.user_id, s.branch_id, s.status, s.opened_at, s.closed_at, s.opening_cash, s.expected_cash, s.counted_cash, s.variance,
              COALESCE((SELECT sum(p.amount) FROM payments p WHERE p.shift_id = s.id AND p.status = 'posted' AND p.method = 'cash'), 0) AS cash_in,
              COALESCE((SELECT sum(p.amount) FROM payments p WHERE p.shift_id = s.id AND p.status = 'posted' AND p.method <> 'cash'), 0) AS other_in,
              COALESCE((SELECT sum(rf.amount) FROM refunds rf WHERE rf.shift_id = s.id AND rf.method = 'cash'), 0) AS cash_out
            FROM cashier_shifts s WHERE s.company_id = ? AND s.opened_at >= ? AND s.opened_at < ? AND s.branch_id IN ($in) ORDER BY s.opened_at DESC LIMIT ?", array_merge([$f['company'], $f['lo'], $f['hi']], $f['branches'], [$limit + 1]));

        $truncated = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $names = $this->userNames(array_column($rows, 'user_id'));
        $br = $this->branchNames($f['company']);

        return ['truncated' => $truncated, 'rows' => array_map(function ($r) use ($names, $br) {
            $closed = $r->status === 'closed';
            $expected = $closed ? $this->m($r->expected_cash) : bcsub(bcadd($this->m($r->opening_cash), $this->m($r->cash_in), 2), $this->m($r->cash_out), 2);

            return ['cashier' => $names[$r->user_id] ?? '—', 'branch' => $br[$r->branch_id] ?? '—', 'opened_at' => $this->iso($r->opened_at), 'closed_at' => $r->closed_at ? $this->iso($r->closed_at) : null, 'opening_cash' => $this->m($r->opening_cash),
                'cash_in' => $this->m($r->cash_in), 'cash_out' => $this->m($r->cash_out), 'other_in' => $this->m($r->other_in), 'expected' => $expected, 'counted' => $closed ? $this->m($r->counted_cash) : null, 'variance' => $closed ? $this->m($r->variance) : null, 'status' => $r->status];
        }, $rows)];
    }

    private function rRefunds(array $f, int $limit): array
    {
        $in = $this->ph($f['branches']);
        $rows = DB::select("SELECT (r.refunded_at AT TIME ZONE ?)::date::text AS d, r.refund_no, r.branch_id, r.method, r.amount, r.reason, r.created_by, r.approved_by FROM refunds r
            WHERE r.company_id = ? AND r.refunded_at >= ? AND r.refunded_at < ? AND r.branch_id IN ($in) ORDER BY r.refunded_at DESC, r.id DESC LIMIT ?", array_merge([$f['tz'], $f['company'], $f['lo'], $f['hi']], $f['branches'], [$limit + 1]));
        $truncated = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $names = $this->userNames(array_merge(array_column($rows, 'created_by'), array_column($rows, 'approved_by')));
        $br = $this->branchNames($f['company']);

        return ['truncated' => $truncated, 'rows' => array_map(fn ($r) => ['day' => $r->d, 'refund_no' => $r->refund_no, 'branch' => $br[$r->branch_id] ?? '—', 'method' => $r->method, 'amount' => $this->m($r->amount), 'reason' => $r->reason,
            'cashier' => $names[$r->created_by] ?? '—', 'approved_by' => $names[$r->approved_by] ?? '—'], $rows)];
    }

    private function rDiscounts(array $f, int $limit): array
    {
        $in = $this->ph($f['branches']);
        $rows = DB::select("SELECT x.* FROM (
              SELECT (d.created_at AT TIME ZONE ?)::date::text AS day, d.created_at AS at, CASE WHEN d.waiver_id IS NOT NULL THEN 'waiver' WHEN d.coupon_id IS NOT NULL THEN 'coupon' ELSE 'discount' END AS entry,
                     i.invoice_no, i.branch_id, d.reason, d.amount, d.approved_by
              FROM discounts d JOIN invoices i ON i.id = d.invoice_id AND i.company_id = d.company_id
              WHERE d.company_id = ? AND d.created_at >= ? AND d.created_at < ? AND i.branch_id IN ($in) AND i.status <> 'void'
              UNION ALL
              SELECT (w.created_at AT TIME ZONE ?)::date::text, w.created_at, 'waiver', i.invoice_no, w.branch_id, w.reason, w.amount, w.approved_by
              FROM waivers w LEFT JOIN invoices i ON i.id = w.invoice_id AND i.company_id = w.company_id
              WHERE w.company_id = ? AND w.created_at >= ? AND w.created_at < ? AND w.branch_id IN ($in) AND w.revoked_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM discounts d2 WHERE d2.waiver_id = w.id)
            ) x ORDER BY x.at DESC LIMIT ?", array_merge([$f['tz'], $f['company'], $f['lo'], $f['hi']], $f['branches'], [$f['tz'], $f['company'], $f['lo'], $f['hi']], $f['branches'], [$limit + 1]));
        $truncated = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $names = $this->userNames(array_column($rows, 'approved_by'));
        $br = $this->branchNames($f['company']);
        $out = array_map(fn ($r) => ['day' => $r->day, 'entry' => $r->entry, 'invoice_no' => $r->invoice_no ?? '—', 'branch' => $br[$r->branch_id] ?? '—', 'reason' => $r->reason, 'amount' => $this->m($r->amount), 'approved_by' => $names[$r->approved_by] ?? '—'], $rows);

        $by = [];

        foreach ($out as $r) {
            $by[$r['entry']] = bcadd($by[$r['entry']] ?? '0.00', $r['amount'], 2);
        }

        return ['truncated' => $truncated, 'rows' => $out, 'breakdown' => array_map(fn ($k, $v) => ['key' => $k, 'amount' => $v], array_keys($by), $by)];
    }

    private function rOutstandingDues(array $f, int $limit): array
    {
        $in = $this->ph($f['branches']);
        $asof = $f['to']->toDateString();
        $party = match ($f['party']) {
            'patient' => ' AND i.corporate_client_id IS NULL', 'corporate' => ' AND i.corporate_client_id IS NOT NULL', default => '',
        };
        $age = '(?::date - COALESCE(i.due_date, (i.issued_at AT TIME ZONE ?)::date))';
        $rows = DB::select("SELECT CASE WHEN i.corporate_client_id IS NOT NULL THEN 'corporate' ELSE 'patient' END AS ptype,
              COALESCE(c.name, p.name) AS party, COALESCE(c.code, p.mrn) AS code, count(*) AS invoices, sum(i.balance) AS balance,
              COALESCE(sum(i.balance) FILTER (WHERE $age <= 0), 0) AS b_current, COALESCE(sum(i.balance) FILTER (WHERE $age BETWEEN 1 AND 30), 0) AS b_1_30,
              COALESCE(sum(i.balance) FILTER (WHERE $age BETWEEN 31 AND 60), 0) AS b_31_60, COALESCE(sum(i.balance) FILTER (WHERE $age BETWEEN 61 AND 90), 0) AS b_61_90, COALESCE(sum(i.balance) FILTER (WHERE $age > 90), 0) AS b_90
            FROM invoices i LEFT JOIN patients p ON p.id = i.patient_id LEFT JOIN corporate_clients c ON c.id = i.corporate_client_id
            WHERE i.company_id = ? AND i.status IN ('issued','partially_paid') AND i.balance > 0 AND i.issued_at < ? AND i.branch_id IN ($in){$party}
            GROUP BY ptype, COALESCE(c.name, p.name), COALESCE(c.code, p.mrn), COALESCE(i.corporate_client_id, i.patient_id) ORDER BY sum(i.balance) DESC LIMIT ?",
            array_merge([$asof, $f['tz'], $asof, $f['tz'], $asof, $f['tz'], $asof, $f['tz'], $asof, $f['tz']], [$f['company'], $f['hi']], $f['branches'], [$limit + 1]));
        $truncated = count($rows) > $limit;

        return ['truncated' => $truncated, 'rows' => array_map(fn ($r) => ['party_type' => $r->ptype, 'party' => $r->party ?? '—', 'code' => $r->code ?? '—', 'invoices' => (int) $r->invoices, 'b_current' => $this->m($r->b_current), 'b_1_30' => $this->m($r->b_1_30),
            'b_31_60' => $this->m($r->b_31_60), 'b_61_90' => $this->m($r->b_61_90), 'b_90' => $this->m($r->b_90), 'balance' => $this->m($r->balance)], array_slice($rows, 0, $limit))];
    }

    // ---- sales ---------------------------------------------------------------------------------------------------------------------------

    private function rRevenueBranch(array $f, int $limit): array
    {
        $cov = $this->coverage($f, 'daily_branch_stats');
        $by = [];

        foreach ($this->branchDays($f, $cov) as $r) {
            $x = &$by[$r['branch_id']];
            $x ??= ['orders' => 0, 'tests' => 0, 'gross' => '0.00', 'discount' => '0.00', 'collected' => '0.00', 'refunded' => '0.00'];
            $x['orders'] += $r['orders'];
            $x['tests'] += $r['tests'];

            foreach (['gross', 'discount', 'collected', 'refunded'] as $k) {
                $x[$k] = bcadd($x[$k], $this->m($r[$k]), 2);
            }

            unset($x);
        }

        $br = $this->branchNames($f['company']);
        $rows = [];

        foreach ($by as $id => $x) {
            $rows[] = ['branch' => $br[$id] ?? '—'] + $x + ['net' => bcsub($x['gross'], $x['discount'], 2)];
        }

        usort($rows, fn ($a, $b) => strcmp($a['branch'], $b['branch']));

        return ['rows' => $rows, 'source' => $this->sourceOf($cov, $f), 'covered' => $this->covered($cov), 'refreshed_at' => $cov['refreshed_at'] ?? null];
    }

    private function rRevenueDepartment(array $f, int $limit): array
    {
        $cov = $this->coverage($f, 'daily_department_stats');
        $by = [];

        foreach ($this->deptDays($f, $cov) as $r) {
            $k = $r['department_id'] ?? '';
            $by[$k] ??= ['items' => 0, 'revenue' => '0.00'];
            $by[$k]['items'] += $r['items'];
            $by[$k]['revenue'] = bcadd($by[$k]['revenue'], $this->m($r['revenue']), 2);
        }

        $names = DB::table('departments')->where('company_id', $f['company'])->pluck('name', 'id')->all();
        $total = array_reduce($by, fn ($s, $x) => bcadd($s, $x['revenue'], 2), '0.00');
        $rows = [];

        foreach ($by as $id => $x) {
            $rows[] = ['department' => $names[$id] ?? '—', 'items' => $x['items'], 'revenue' => $x['revenue'], 'share' => bccomp($total, '0', 2) > 0 ? number_format((float) bcdiv(bcmul($x['revenue'], '100', 4), $total, 4), 1, '.', '') : '0.0'];
        }

        usort($rows, fn ($a, $b) => bccomp($b['revenue'], $a['revenue'], 2));

        return ['rows' => $rows, 'source' => $this->sourceOf($cov, $f), 'covered' => $this->covered($cov), 'refreshed_at' => $cov['refreshed_at'] ?? null];
    }

    private function rRevenueTest(array $f, int $limit): array
    {
        $in = $this->ph($f['branches']);
        $dept = $f['department_id'] ? ' AND t.department_id = ?' : '';
        $bind = array_merge([$f['company'], $f['lo'], $f['hi']], $f['branches'], $f['department_id'] ? [$f['department_id']] : []);
        $from = "FROM order_items oi JOIN orders o ON o.id = oi.order_id JOIN tests t ON t.id = oi.test_id LEFT JOIN departments d ON d.id = t.department_id
            WHERE o.company_id = ? AND o.ordered_at >= ? AND o.ordered_at < ? AND o.branch_id IN ($in) AND oi.item_type = 'test' AND oi.status <> 'cancelled'{$dept}";
        $rows = DB::select("SELECT t.code, t.name, d.name AS dept, count(*) AS items, COALESCE(sum(oi.net_price), 0) AS revenue {$from} GROUP BY t.id, t.code, t.name, d.name ORDER BY sum(oi.net_price) DESC NULLS LAST, t.name LIMIT ?", array_merge($bind, [$limit + 1]));
        $truncated = count($rows) > $limit;
        $totals = null;

        if ($truncated) {
            $t = DB::selectOne("SELECT count(*) AS items, COALESCE(sum(oi.net_price), 0) AS revenue {$from}", $bind);
            $totals = ['items' => (int) $t->items, 'revenue' => $this->m($t->revenue), 'avg_price' => null];
        }

        $out = array_map(fn ($r) => ['code' => $r->code, 'test' => $r->name, 'department' => $r->dept ?? '—', 'items' => (int) $r->items, 'revenue' => $this->m($r->revenue), 'avg_price' => $this->m($r->items > 0 ? $r->revenue / $r->items : 0)], array_slice($rows, 0, $limit));

        return ['rows' => $out, 'truncated' => $truncated, 'totals' => $totals];
    }

    private function rRevenueDoctor(array $f, int $limit): array
    {
        return $this->revenueBy($f, $limit, 'o.referrer_id', 'referrers', 'referrer', fn ($name, $kind) => ['referrer' => $name ?? 'Self / no referrer', 'kind' => $kind ?? '—']);
    }

    private function rRevenueCentre(array $f, int $limit): array
    {
        return $this->revenueBy($f, $limit, 'o.collection_centre_id', 'collection_centres', 'centre', fn ($name) => ['centre' => $name ?? 'Main laboratory (no centre)']);
    }

    private function revenueBy(array $f, int $limit, string $col, string $table, string $label, \Closure $shape): array
    {
        $in = $this->ph($f['branches']);
        $kind = $table === 'referrers' ? 'x.kind' : 'NULL::text';
        $rows = DB::select("SELECT $col AS gid, x.name, $kind AS kind, count(DISTINCT o.id) AS orders, count(*) AS items, COALESCE(sum(oi.net_price), 0) AS revenue
            FROM order_items oi JOIN orders o ON o.id = oi.order_id LEFT JOIN $table x ON x.id = $col
            WHERE o.company_id = ? AND o.ordered_at >= ? AND o.ordered_at < ? AND o.branch_id IN ($in) AND oi.item_type = 'test' AND oi.status <> 'cancelled'
            GROUP BY $col, x.name, kind ORDER BY sum(oi.net_price) DESC NULLS LAST LIMIT ?", array_merge([$f['company'], $f['lo'], $f['hi']], $f['branches'], [$limit + 1]));

        return ['truncated' => count($rows) > $limit, 'rows' => array_map(fn ($r) => $shape($r->name, $r->kind) + ['orders' => (int) $r->orders, 'items' => (int) $r->items, 'revenue' => $this->m($r->revenue)], array_slice($rows, 0, $limit))];
    }

    private function rReferralCommission(array $f, int $limit): array
    {
        $in = $this->ph($f['branches']);
        $rows = DB::select("SELECT r.name, r.kind, count(*) AS lines, COALESCE(sum(rc.basis_amount) FILTER (WHERE rc.status <> 'cancelled'), 0) AS basis,
              COALESCE(sum(rc.commission_amount) FILTER (WHERE rc.status IN ('accrued','approved')), 0) AS pending, COALESCE(sum(rc.commission_amount) FILTER (WHERE rc.status = 'paid'), 0) AS paid,
              COALESCE(sum(rc.commission_amount) FILTER (WHERE rc.status = 'cancelled'), 0) AS cancelled
            FROM referrer_commissions rc JOIN referrers r ON r.id = rc.referrer_id JOIN invoice_items ii ON ii.id = rc.invoice_item_id JOIN invoices i ON i.id = ii.invoice_id
            WHERE rc.company_id = ? AND rc.accrued_at >= ? AND rc.accrued_at < ? AND i.branch_id IN ($in) GROUP BY r.id, r.name, r.kind ORDER BY sum(rc.commission_amount) FILTER (WHERE rc.status <> 'cancelled') DESC NULLS LAST LIMIT ?",
            array_merge([$f['company'], $f['lo'], $f['hi']], $f['branches'], [$limit + 1]));

        return ['truncated' => count($rows) > $limit, 'rows' => array_map(fn ($r) => ['referrer' => $r->name, 'kind' => $r->kind, 'lines' => (int) $r->lines, 'basis' => $this->m($r->basis), 'comm_pending' => $this->m($r->pending), 'comm_paid' => $this->m($r->paid),
            'comm_total' => bcadd($this->m($r->pending), $this->m($r->paid), 2), 'comm_cancelled' => $this->m($r->cancelled)], array_slice($rows, 0, $limit))];
    }

    // ---- lab -----------------------------------------------------------------------------------------------------------------------------

    private function rVolumeTrend(array $f, int $limit): array
    {
        $cov = $this->coverage($f, 'daily_branch_stats');
        $by = [];

        foreach ($this->branchDays($f, $cov) as $r) {
            $x = &$by[$r['d']];
            $x ??= ['day' => $r['d'], 'orders' => 0, 'cancelled' => 0, 'tests' => 0, 'patients' => 0, 'reports' => 0, 'critical' => 0];

            foreach (['orders', 'cancelled', 'tests', 'patients', 'reports', 'critical'] as $k) {
                $x[$k] += $r[$k];
            }

            unset($x);
        }

        krsort($by);

        return ['rows' => array_values($by), 'source' => $this->sourceOf($cov, $f), 'covered' => $this->covered($cov), 'refreshed_at' => $cov['refreshed_at'] ?? null];
    }

    private function rTatDepartment(array $f, int $limit): array
    {
        $cov = $this->coverage($f, 'daily_department_stats');
        $by = [];

        foreach ($this->deptDays($f, $cov) as $r) {
            $k = $r['department_id'] ?? '';
            $by[$k] ??= ['items' => 0, 'breaches' => 0, 'w' => 0, 'sum' => 0.0];
            $by[$k]['items'] += $r['items'];
            $by[$k]['breaches'] += $r['breaches'];

            if ($r['avg_tat'] !== null && $r['approved'] > 0) {   // the average covers released tests: weight a day by how many were released
                $by[$k]['w'] += $r['approved'];
                $by[$k]['sum'] += $r['avg_tat'] * $r['approved'];
            }
        }

        $names = DB::table('departments')->where('company_id', $f['company'])->pluck('name', 'id')->all();
        $rows = [];

        foreach ($by as $id => $x) {
            $rows[] = ['department' => $names[$id] ?? '—', 'items' => $x['items'], 'avg_tat' => $x['w'] > 0 ? (int) round($x['sum'] / $x['w']) : null, 'breaches' => $x['breaches'], 'breach_pct' => $this->pct($x['breaches'], $x['items'])];
        }

        usort($rows, fn ($a, $b) => strcmp($a['department'], $b['department']));
        $items = array_sum(array_column($rows, 'items'));
        $br = array_sum(array_column($rows, 'breaches'));

        return ['rows' => $rows, 'totals' => ['items' => $items, 'breaches' => $br, 'breach_pct' => $this->pct($br, $items)], 'source' => $this->sourceOf($cov, $f), 'covered' => $this->covered($cov), 'refreshed_at' => $cov['refreshed_at'] ?? null];
    }

    private function rTatBreaches(array $f, int $limit): array
    {
        $in = $this->ph($f['branches']);
        $dept = $f['department_id'] ? ' AND t.department_id = ?' : '';
        $rows = DB::select("SELECT o.order_no, t.name AS test, d.name AS dept, o.branch_id, o.ordered_at, oi.tat_due_at, rel.released_at, round(extract(epoch FROM (COALESCE(rel.released_at, now()) - oi.tat_due_at)) / 60.0) AS late
            FROM order_items oi JOIN orders o ON o.id = oi.order_id JOIN tests t ON t.id = oi.test_id LEFT JOIN departments d ON d.id = t.department_id
            LEFT JOIN LATERAL (SELECT max(r.approved_at) AS released_at FROM results r WHERE r.order_item_id = oi.id AND r.status IN ('approved','amended')) rel ON true
            WHERE o.company_id = ? AND o.ordered_at >= ? AND o.ordered_at < ? AND o.branch_id IN ($in) AND oi.status <> 'cancelled' AND oi.item_type = 'test' AND oi.tat_due_at IS NOT NULL
              AND COALESCE(rel.released_at, now()) > oi.tat_due_at{$dept} ORDER BY COALESCE(rel.released_at, now()) - oi.tat_due_at DESC, o.order_no LIMIT ?",
            array_merge([$f['company'], $f['lo'], $f['hi']], $f['branches'], $f['department_id'] ? [$f['department_id']] : [], [$limit + 1]));
        $br = $this->branchNames($f['company']);

        return ['truncated' => count($rows) > $limit, 'rows' => array_map(fn ($r) => ['order_no' => $r->order_no, 'test' => $r->test, 'department' => $r->dept ?? '—', 'branch' => $br[$r->branch_id] ?? '—', 'ordered_at' => $this->iso($r->ordered_at), 'due_at' => $this->iso($r->tat_due_at),
            'released_at' => $r->released_at ? $this->iso($r->released_at) : null, 'late_min' => (int) $r->late], array_slice($rows, 0, $limit))];
    }

    private function rPendingWork(array $f, int $limit): array
    {
        $in = $this->ph($f['branches']);
        $dept = $f['department_id'] ? ' AND t.department_id = ?' : '';
        $od = $f['overdue'] ? ' AND oi.tat_due_at < now()' : '';
        $rows = DB::select("SELECT o.order_no, t.name AS test, d.name AS dept, o.branch_id, oi.status, o.ordered_at, oi.tat_due_at, CASE WHEN oi.tat_due_at < now() THEN round(extract(epoch FROM (now() - oi.tat_due_at)) / 60.0) END AS late
            FROM order_items oi JOIN orders o ON o.id = oi.order_id JOIN tests t ON t.id = oi.test_id LEFT JOIN departments d ON d.id = t.department_id
            WHERE o.company_id = ? AND o.ordered_at >= ? AND o.ordered_at < ? AND o.branch_id IN ($in) AND o.status <> 'cancelled' AND oi.item_type = 'test'
              AND oi.status IN ('pending','sample_collected','in_progress','resulted','verified'){$dept}{$od} ORDER BY (oi.tat_due_at IS NULL), oi.tat_due_at ASC, o.order_no LIMIT ?",
            array_merge([$f['company'], $f['lo'], $f['hi']], $f['branches'], $f['department_id'] ? [$f['department_id']] : [], [$limit + 1]));
        $br = $this->branchNames($f['company']);

        return ['truncated' => count($rows) > $limit, 'rows' => array_map(fn ($r) => ['order_no' => $r->order_no, 'test' => $r->test, 'department' => $r->dept ?? '—', 'branch' => $br[$r->branch_id] ?? '—', 'status' => $r->status, 'ordered_at' => $this->iso($r->ordered_at),
            'due_at' => $r->tat_due_at ? $this->iso($r->tat_due_at) : null, 'late_min' => $r->late === null ? null : (int) $r->late], array_slice($rows, 0, $limit))];
    }

    private function rPendingSamples(array $f, int $limit): array
    {
        $in = $this->ph($f['branches']);
        $rows = DB::select("SELECT s.barcode, o.order_no, s.branch_id, s.status, o.ordered_at, s.collected_at, floor(extract(epoch FROM (now() - COALESCE(s.collected_at, s.created_at))) / 3600.0) AS age
            FROM samples s JOIN orders o ON o.id = s.order_id
            WHERE s.company_id = ? AND s.status IN ('pending','collected') AND o.status <> 'cancelled' AND o.ordered_at >= ? AND o.ordered_at < ? AND s.branch_id IN ($in) ORDER BY COALESCE(s.collected_at, s.created_at) ASC LIMIT ?",
            array_merge([$f['company'], $f['lo'], $f['hi']], $f['branches'], [$limit + 1]));
        $br = $this->branchNames($f['company']);

        return ['truncated' => count($rows) > $limit, 'rows' => array_map(fn ($r) => ['barcode' => $r->barcode, 'order_no' => $r->order_no, 'branch' => $br[$r->branch_id] ?? '—', 'status' => $r->status, 'ordered_at' => $this->iso($r->ordered_at),
            'collected_at' => $r->collected_at ? $this->iso($r->collected_at) : null, 'age_h' => (int) $r->age], array_slice($rows, 0, $limit))];
    }

    // ---- quality -------------------------------------------------------------------------------------------------------------------------

    private function rRejectedSamples(array $f, int $limit): array
    {
        $in = $this->ph($f['branches']);
        $rows = DB::select("SELECT (s.rejected_at AT TIME ZONE ?)::date::text AS d, s.barcode, o.order_no, s.branch_id, rr.name AS reason, rr.requires_recollection, s.rejection_note
            FROM samples s JOIN orders o ON o.id = s.order_id LEFT JOIN rejection_reasons rr ON rr.id = s.rejection_reason_id
            WHERE s.company_id = ? AND s.status = 'rejected' AND s.rejected_at >= ? AND s.rejected_at < ? AND s.branch_id IN ($in) ORDER BY s.rejected_at DESC LIMIT ?",
            array_merge([$f['tz'], $f['company'], $f['lo'], $f['hi']], $f['branches'], [$limit + 1]));
        $br = $this->branchNames($f['company']);

        return ['truncated' => count($rows) > $limit, 'rows' => array_map(fn ($r) => ['day' => $r->d, 'barcode' => $r->barcode, 'order_no' => $r->order_no, 'branch' => $br[$r->branch_id] ?? '—', 'reason' => $r->reason ?? '—',
            'recollect' => $r->requires_recollection ? 'yes' : 'no', 'note' => $r->rejection_note], array_slice($rows, 0, $limit))];
    }

    private function rRepeatTests(array $f, int $limit): array
    {
        $in = $this->ph($f['branches']);
        $rows = DB::select("SELECT p.mrn, t.name AS test, o2.branch_id, prev.ordered_at AS first_at, o2.ordered_at AS repeat_at, (o2.ordered_at::date - prev.ordered_at::date) AS gap
            FROM order_items i2 JOIN orders o2 ON o2.id = i2.order_id JOIN tests t ON t.id = i2.test_id AND t.repeat_warning_days IS NOT NULL
            JOIN LATERAL (SELECT o1.ordered_at FROM order_items i1 JOIN orders o1 ON o1.id = i1.order_id
                          WHERE o1.company_id = o2.company_id AND o1.patient_id = o2.patient_id AND i1.test_id = i2.test_id AND i1.status <> 'cancelled' AND o1.status <> 'cancelled'
                            AND o1.branch_id IN ($in) AND o1.ordered_at < o2.ordered_at AND o1.ordered_at >= o2.ordered_at - (t.repeat_warning_days * interval '1 day') ORDER BY o1.ordered_at DESC LIMIT 1) prev ON true
            JOIN patients p ON p.id = o2.patient_id
            WHERE o2.company_id = ? AND o2.ordered_at >= ? AND o2.ordered_at < ? AND o2.branch_id IN ($in) AND i2.status <> 'cancelled' AND o2.status <> 'cancelled' AND i2.item_type = 'test'
            ORDER BY o2.ordered_at DESC, p.mrn LIMIT ?", array_merge($f['branches'], [$f['company'], $f['lo'], $f['hi']], $f['branches'], [$limit + 1]));
        $br = $this->branchNames($f['company']);

        return ['truncated' => count($rows) > $limit, 'rows' => array_map(fn ($r) => ['mrn' => $r->mrn, 'test' => $r->test, 'branch' => $br[$r->branch_id] ?? '—', 'first_at' => $this->iso($r->first_at), 'repeat_at' => $this->iso($r->repeat_at), 'gap_days' => (int) $r->gap], array_slice($rows, 0, $limit))];
    }

    private function rAbnormalCritical(array $f, int $limit): array
    {
        $in = $this->ph($f['branches']);
        $rows = DB::select("SELECT t.department_id, count(*) AS results, count(*) FILTER (WHERE r.flag IS NOT NULL AND r.flag <> 'normal') AS abnormal, count(*) FILTER (WHERE r.is_critical) AS critical,
              count(*) FILTER (WHERE r.is_critical AND r.critical_notified_at IS NOT NULL) AS notified
            FROM results r JOIN order_items oi ON oi.id = r.order_item_id JOIN orders o ON o.id = oi.order_id JOIN tests t ON t.id = oi.test_id
            WHERE r.company_id = ? AND r.entered_at >= ? AND r.entered_at < ? AND r.status NOT IN ('pending','draft') AND o.branch_id IN ($in) GROUP BY t.department_id", array_merge([$f['company'], $f['lo'], $f['hi']], $f['branches']));
        $am = DB::select("SELECT t.department_id, count(*) AS amended FROM result_amendments a JOIN results r ON r.id = a.result_id JOIN order_items oi ON oi.id = r.order_item_id JOIN orders o ON o.id = oi.order_id JOIN tests t ON t.id = oi.test_id
            WHERE a.company_id = ? AND a.amended_at >= ? AND a.amended_at < ? AND o.branch_id IN ($in) GROUP BY t.department_id", array_merge([$f['company'], $f['lo'], $f['hi']], $f['branches']));
        $amended = [];

        foreach ($am as $a) {
            $amended[$a->department_id ?? ''] = (int) $a->amended;
        }

        $names = DB::table('departments')->where('company_id', $f['company'])->pluck('name', 'id')->all();
        $out = [];

        foreach ($rows as $r) {
            $out[] = ['department' => $names[$r->department_id] ?? '—', 'results' => (int) $r->results, 'abnormal' => (int) $r->abnormal, 'abnormal_pct' => $this->pct((int) $r->abnormal, (int) $r->results), 'critical' => (int) $r->critical, 'notified' => (int) $r->notified, 'amended' => $amended[$r->department_id ?? ''] ?? 0];
        }

        usort($out, fn ($a, $b) => strcmp($a['department'], $b['department']));
        $t = ['results' => array_sum(array_column($out, 'results')), 'abnormal' => array_sum(array_column($out, 'abnormal')), 'critical' => array_sum(array_column($out, 'critical')), 'notified' => array_sum(array_column($out, 'notified')), 'amended' => array_sum(array_column($out, 'amended'))];
        $t['abnormal_pct'] = $this->pct($t['abnormal'], $t['results']);

        return ['rows' => $out, 'totals' => $t];
    }

    // ---- store ---------------------------------------------------------------------------------------------------------------------------

    private function rStock(array $f, int $limit): array
    {
        $in = $this->ph($f['branches']);
        $today = '(now() AT TIME ZONE ?)::date';
        $rows = DB::select("SELECT i.sku, i.name, i.category, i.reorder_level,
              COALESCE(sum(sb.quantity_on_hand) FILTER (WHERE NOT sb.is_quarantined AND (sb.expiry_date IS NULL OR sb.expiry_date >= $today)), 0) AS usable,
              COALESCE(sum(sb.quantity_on_hand) FILTER (WHERE sb.expiry_date < $today), 0) AS expired,
              COALESCE(sum(sb.quantity_on_hand) FILTER (WHERE sb.expiry_date >= $today AND sb.expiry_date <= $today + ?::int), 0) AS expiring,
              min(sb.expiry_date) FILTER (WHERE sb.quantity_on_hand > 0 AND sb.expiry_date >= $today) AS next_expiry
            FROM items i LEFT JOIN stock_batches sb ON sb.item_id = i.id AND sb.company_id = i.company_id AND sb.branch_id IN ($in) AND sb.quantity_on_hand > 0
            WHERE i.company_id = ? AND i.is_active AND i.deleted_at IS NULL GROUP BY i.id, i.sku, i.name, i.category, i.reorder_level
            HAVING (i.reorder_level > 0 AND COALESCE(sum(sb.quantity_on_hand) FILTER (WHERE NOT sb.is_quarantined AND (sb.expiry_date IS NULL OR sb.expiry_date >= $today)), 0) <= i.reorder_level)
                OR COALESCE(sum(sb.quantity_on_hand) FILTER (WHERE sb.expiry_date < $today), 0) > 0
                OR COALESCE(sum(sb.quantity_on_hand) FILTER (WHERE sb.expiry_date >= $today AND sb.expiry_date <= $today + ?::int), 0) > 0
            ORDER BY i.name LIMIT ?", array_merge([$f['tz'], $f['tz'], $f['tz'], $f['tz'], $f['days'], $f['tz']], $f['branches'], [$f['company'], $f['tz'], $f['tz'], $f['tz'], $f['tz'], $f['days'], $limit + 1]));

        return ['truncated' => count($rows) > $limit, 'rows' => array_map(function ($r) {
            $usable = (float) $r->usable;
            $status = (float) $r->expired > 0 ? 'expired' : ($usable <= 0 ? 'out' : ($usable <= (float) $r->reorder_level ? 'low' : 'expiring'));

            return ['sku' => $r->sku, 'item' => $r->name, 'category' => $r->category ?? '—', 'on_hand' => (int) round($usable), 'reorder_level' => (int) round((float) $r->reorder_level), 'expired_qty' => (int) round((float) $r->expired),
                'expiring_qty' => (int) round((float) $r->expiring), 'next_expiry' => $r->next_expiry, 'stock_status' => $status];
        }, array_slice($rows, 0, $limit))];
    }

    private function iso(mixed $v): string
    {
        return CarbonImmutable::parse((string) $v)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
