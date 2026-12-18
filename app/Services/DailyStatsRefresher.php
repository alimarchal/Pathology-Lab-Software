<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rebuilds the dashboard summary rows (daily_branch_stats, daily_department_stats) for one company and a date range.
 * Set-based SQL does the aggregation (one pass per source table); rows of the range are replaced inside one transaction,
 * so readers never see a half-built day. Days are cut in the company's timezone. Safe to run any time, any number of times.
 */
class DailyStatsRefresher
{
    /** @return array{branch_rows: int, department_rows: int} */
    public function refresh(string $companyId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $tz = (string) DB::table('companies')->where('id', $companyId)->value('timezone');

        if ($tz === '') {
            return ['branch_rows' => 0, 'department_rows' => 0];
        }

        $f = $from->toDateString();
        $t = $to->toDateString();
        // timestamp window one day wider on each side so the index range scan is safe for any timezone offset; exact day filter follows
        $lo = $from->subDay()->toDateTimeString();
        $hi = $to->addDays(2)->toDateTimeString();

        return DB::transaction(function () use ($companyId, $tz, $f, $t, $lo, $hi) {
            // one refresh per company at a time: the 10-minute schedule, the nightly run and a manual lab:refresh-stats may overlap, and two
            // delete+insert passes over the same days would otherwise end in a unique violation on daily_*_stats_scope_uq (the second waits here instead)
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 21))', ['daily-stats:'.$companyId]);

            $branchRows = DB::select(<<<'SQL'
WITH src AS (
    SELECT o.branch_id, (o.ordered_at AT TIME ZONE :tz1)::date AS d,
           1 AS orders_count, (o.status = 'cancelled')::int AS orders_cancelled, 0 AS patients_registered, 0 AS tests_ordered, 0 AS reports_released,
           0 AS critical_results, 0 AS invoices_issued, 0::numeric AS gross, 0::numeric AS discount, 0::numeric AS collected, 0::numeric AS refunded
    FROM orders o WHERE o.company_id = :c1 AND o.ordered_at >= :lo1 AND o.ordered_at < :hi1
  UNION ALL
    SELECT p.registered_branch_id, (p.created_at AT TIME ZONE :tz2)::date, 0,0,1,0,0,0,0, 0,0,0,0
    FROM patients p WHERE p.company_id = :c2 AND p.created_at >= :lo2 AND p.created_at < :hi2 AND p.deleted_at IS NULL
  UNION ALL
    SELECT o.branch_id, (o.ordered_at AT TIME ZONE :tz3)::date, 0,0,0,1,0,0,0, 0,0,0,0
    FROM order_items oi JOIN orders o ON o.id = oi.order_id
    WHERE o.company_id = :c3 AND o.ordered_at >= :lo3 AND o.ordered_at < :hi3 AND oi.status <> 'cancelled' AND oi.item_type = 'test'
  UNION ALL
    SELECT o.branch_id, (rp.generated_at AT TIME ZONE :tz4)::date, 0,0,0,0,1,0,0, 0,0,0,0
    FROM reports rp JOIN orders o ON o.id = rp.order_id
    WHERE rp.company_id = :c4 AND rp.status = 'final' AND rp.generated_at >= :lo4 AND rp.generated_at < :hi4
  UNION ALL
    SELECT o.branch_id, (r.entered_at AT TIME ZONE :tz5)::date, 0,0,0,0,0,1,0, 0,0,0,0
    FROM results r JOIN order_items oi ON oi.id = r.order_item_id JOIN orders o ON o.id = oi.order_id
    WHERE r.company_id = :c5 AND r.is_critical AND r.entered_at >= :lo5 AND r.entered_at < :hi5
  UNION ALL
    SELECT i.branch_id, (i.issued_at AT TIME ZONE :tz6)::date, 0,0,0,0,0,0,1, i.subtotal, i.discount_total, 0,0
    FROM invoices i WHERE i.company_id = :c6 AND i.status NOT IN ('draft','void') AND i.issued_at >= :lo6 AND i.issued_at < :hi6
  UNION ALL
    SELECT pm.branch_id, (pm.received_at AT TIME ZONE :tz7)::date, 0,0,0,0,0,0,0, 0,0, pm.amount, 0
    FROM payments pm WHERE pm.company_id = :c7 AND pm.status = 'posted' AND pm.received_at >= :lo7 AND pm.received_at < :hi7
  UNION ALL
    SELECT rf.branch_id, (rf.refunded_at AT TIME ZONE :tz8)::date, 0,0,0,0,0,0,0, 0,0,0, rf.amount
    FROM refunds rf WHERE rf.company_id = :c8 AND rf.refunded_at >= :lo8 AND rf.refunded_at < :hi8
)
SELECT branch_id, d, sum(orders_count) AS orders_count, sum(orders_cancelled) AS orders_cancelled, sum(patients_registered) AS patients_registered,
       sum(tests_ordered) AS tests_ordered, sum(reports_released) AS reports_released, sum(critical_results) AS critical_results,
       sum(invoices_issued) AS invoices_issued, sum(gross) AS gross, sum(discount) AS discount, sum(gross) - sum(discount) AS net, sum(collected) AS collected, sum(refunded) AS refunded
FROM src WHERE d BETWEEN :f AND :t GROUP BY branch_id, d
SQL, $this->bind(['tz' => $tz, 'c' => $companyId, 'lo' => $lo, 'hi' => $hi], 8) + ['f' => $f, 't' => $t]);

            DB::table('daily_branch_stats')->where('company_id', $companyId)->whereBetween('stat_date', [$f, $t])->delete();

            foreach (array_chunk($branchRows, 500) as $chunk) {
                DB::table('daily_branch_stats')->insert(array_map(fn ($r) => [
                    'id' => Str::uuid7()->toString(), 'company_id' => $companyId, 'branch_id' => $r->branch_id, 'stat_date' => $r->d,
                    'orders_count' => $r->orders_count, 'orders_cancelled' => $r->orders_cancelled, 'patients_registered' => $r->patients_registered,
                    'tests_ordered' => $r->tests_ordered, 'reports_released' => $r->reports_released, 'critical_results' => $r->critical_results,
                    'invoices_issued' => $r->invoices_issued, 'gross_amount' => $r->gross, 'discount_amount' => $r->discount,
                    'net_amount' => $r->net, 'collected_amount' => $r->collected, 'refunded_amount' => $r->refunded, 'refreshed_at' => now(),
                ], $chunk));
            }

            // Department workload: cohort = day the order was placed; test lines only (package lines have no department).
            $deptRows = DB::select(<<<'SQL'
SELECT o.branch_id, t.department_id, (o.ordered_at AT TIME ZONE :tz)::date AS d,
       count(*) AS items_ordered,
       count(*) FILTER (WHERE oi.status IN ('resulted','verified','approved')) AS items_resulted,
       count(*) FILTER (WHERE oi.status = 'approved') AS items_approved,
       round((avg(GREATEST(extract(epoch FROM (rel.released_at - o.ordered_at)) / 60.0, 0)) FILTER (WHERE rel.released_at IS NOT NULL))::numeric, 1) AS avg_tat_minutes,
       count(*) FILTER (WHERE oi.tat_due_at IS NOT NULL AND COALESCE(rel.released_at, now()) > oi.tat_due_at AND oi.status <> 'cancelled') AS tat_breaches,
       COALESCE(sum(oi.net_price), 0) AS revenue
FROM order_items oi
JOIN orders o ON o.id = oi.order_id
JOIN tests t ON t.id = oi.test_id
LEFT JOIN LATERAL (
    SELECT max(r.approved_at) AS released_at FROM results r WHERE r.order_item_id = oi.id AND r.status IN ('approved','amended')
) rel ON true
WHERE o.company_id = :c AND o.ordered_at >= :lo AND o.ordered_at < :hi AND oi.status <> 'cancelled' AND oi.item_type = 'test'
  AND (o.ordered_at AT TIME ZONE :tz)::date BETWEEN :f AND :t
GROUP BY o.branch_id, t.department_id, d
SQL, ['tz' => $tz, 'c' => $companyId, 'lo' => $lo, 'hi' => $hi, 'f' => $f, 't' => $t]);

            DB::table('daily_department_stats')->where('company_id', $companyId)->whereBetween('stat_date', [$f, $t])->delete();

            foreach (array_chunk($deptRows, 500) as $chunk) {
                DB::table('daily_department_stats')->insert(array_map(fn ($r) => [
                    'id' => Str::uuid7()->toString(), 'company_id' => $companyId, 'branch_id' => $r->branch_id, 'department_id' => $r->department_id,
                    'stat_date' => $r->d, 'items_ordered' => $r->items_ordered, 'items_resulted' => $r->items_resulted, 'items_approved' => $r->items_approved,
                    'avg_tat_minutes' => $r->avg_tat_minutes, 'tat_breaches' => $r->tat_breaches, 'revenue' => $r->revenue, 'refreshed_at' => now(),
                ], $chunk));
            }

            return ['branch_rows' => count($branchRows), 'department_rows' => count($deptRows)];
        });
    }

    /** PDO cannot reuse one named placeholder many times with emulation off; expand tz/c/lo/hi into tz1..tzN etc. */
    private function bind(array $base, int $n): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            foreach ($base as $k => $v) {
                $out[$k.$i] = $v;
            }
        }

        return $out;
    }
}
