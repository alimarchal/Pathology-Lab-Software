<?php

namespace App\Services\Admin;

use App\Models\Billing\Invoice;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Which numbers a person sees first. The effective permissions choose a profile (never the role NAME, so custom roles work), the profile orders the
 * tiles, and a tile without its permission is neither counted nor sent. The stages of the lab's work that are not a tile already form the "Work
 * waiting" list, followed by what else needs a look and is not zero. No number is sent twice, and each opens the list it counts, so the SQL here
 * follows the filter of that list.
 */
class DashboardTiles
{
    /** counter => permissions (any of) that may see it */
    private const PERMISSIONS = [
        'orders_today' => ['orders.view'], 'patients_today' => ['orders.view'], 'reports_pending' => ['orders.view'],
        'collected_today' => ['analytics.financial'], 'billed_today' => ['analytics.financial'], 'expenses_month' => ['finance.view'],
        'dues_total' => ['invoices.view'], 'dues_overdue' => ['invoices.view'], 'open_shifts' => ['shifts.view_all'],
        'to_collect' => ['samples.view'], 'to_receive' => ['samples.view'],
        'to_enter' => ['results.view'], 'overdue' => ['results.view'],
        'to_verify' => ['results.verify', 'results.approve', 'imaging.verify', 'imaging.approve'], 'to_approve' => ['results.verify', 'results.approve', 'imaging.verify', 'imaging.approve'],
        'critical_calls' => ['results.notify_critical', 'results.approve', 'results.enter'], 'issued_today' => ['reports.view'],
        'appointments_today' => ['appointments.view'], 'no_shows_today' => ['appointments.view'], 'home_pending' => ['appointments.view'],
        'transfers_incoming' => ['samples.receive_transfer', 'samples.transfer'], 'transfers_outgoing' => ['samples.receive_transfer', 'samples.transfer'],
        'low_stock' => ['stock.view'], 'expiring' => ['stock.view'], 'open_pos' => ['purchase_orders.view'],
        'qc_attention' => ['qc.view'], 'repeat_tests_today' => ['orders.create', 'results.view'],
    ];

    /** Tiles per profile, most important first. */
    private const PROFILES = [
        'management' => ['orders_today', 'collected_today', 'dues_total', 'appointments_today'],
        'verifier' => ['to_verify', 'to_approve', 'critical_calls', 'issued_today'],
        'accountant' => ['collected_today', 'expenses_month', 'dues_total', 'open_shifts'],
        'technician' => ['to_receive', 'to_enter', 'critical_calls', 'overdue'],
        'reception' => ['orders_today', 'to_collect', 'appointments_today', 'dues_total'],
        'collector' => ['to_collect', 'home_pending', 'appointments_today', 'transfers_outgoing'],
        'store' => ['low_stock', 'expiring', 'open_pos'],
        'staff' => [],
    ];

    /** Fills a free place when a profile tile is not permitted or its module is off. */
    private const FILL = ['orders_today', 'reports_pending', 'to_collect', 'to_enter', 'dues_total', 'appointments_today', 'low_stock', 'open_pos'];

    /** The lab's work, the urgent first and then stage by stage; shown at zero too, so every stage keeps its place. */
    private const WORK = ['critical_calls', 'overdue', 'to_collect', 'to_receive', 'to_enter', 'to_verify', 'to_approve'];

    /** Shown under the work, only when not zero. */
    private const ATTENTION = ['qc_attention', 'transfers_incoming', 'transfers_outgoing', 'home_pending', 'low_stock', 'expiring', 'no_shows_today', 'repeat_tests_today'];

    /** Second number under a tile. */
    private const HINTS = ['orders_today' => 'patients_today', 'collected_today' => 'billed_today', 'dues_total' => 'dues_overdue'];

    private const MONEY = ['collected_today', 'billed_today', 'expenses_month', 'dues_total'];

    /** Test lines that arrived at (or are on the way to) one of my branches on a transfer: the worklist holds them next to the branch's own. */
    private const REFERRED_IN = "select soi.order_item_id from sample_transfers st join sample_order_items soi on soi.company_id = st.company_id and soi.sample_id = st.sample_id where st.company_id = :c and st.to_branch_id = any(:b::uuid[]) and st.status in ('in_transit','received')";

    private const MY_LINES = '(o.branch_id = any(:b::uuid[]) or oi.id = any(array('.self::REFERRED_IN.')))';

    /**
     * @param  list<string>  $allowed
     * @return array{tiles: list<string>, work: list<string>, attention: list<string>}
     */
    public function pick(array $allowed): array
    {
        $may = fn (string $key) => array_intersect(self::PERMISSIONS[$key], $allowed) !== [];
        $profile = $this->profile($allowed);
        $tiles = array_values(array_filter(self::PROFILES[$profile], $may));
        if (count($tiles) < 4) {
            $tiles = array_slice(array_values(array_unique([...$tiles, ...array_filter(self::FILL, $may)])), 0, 4);
        }

        $rest = fn (array $keys) => array_values(array_diff(array_filter($keys, $may), $tiles));

        return ['tiles' => $tiles, 'work' => $rest(self::WORK), 'attention' => $rest(self::ATTENTION)];
    }

    /**
     * All counters of the picked tiles in one statement.
     *
     * @param  array{tiles: list<string>, work: list<string>, attention: list<string>}  $picked
     * @param  list<string>  $branchIds
     * @return array<string, int|string>
     */
    public function count(array $picked, string $company, array $branchIds, CarbonImmutable $now): array
    {
        $keys = array_values(array_unique([...$picked['tiles'], ...$picked['work'], ...$picked['attention'], ...array_values(array_intersect_key(self::HINTS, array_flip($picked['tiles'])))]));
        if ($keys === []) {
            return [];
        }

        [$sql, $bind] = $this->bind(
            'select '.implode(', ', array_map(fn (string $k) => '('.$this->sql($k).") as {$k}", $keys)),
            $this->values($company, $branchIds) + ['today' => $now->toDateString(), 'since' => $now->startOfDay()->toIso8601String(), 'month' => $now->startOfMonth()->toDateString()],
        );
        $row = (array) DB::selectOne($sql, $bind);

        return array_combine($keys, array_map(fn (string $k) => in_array($k, self::MONEY, true) ? (string) $row[$k] : (int) $row[$k], $keys));
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, int|string>  $live
     * @param  list<string>  $allowed
     * @return list<array{key: string, value: int|string, money: bool, href: ?string, hint: int|string|null}>
     */
    public function present(array $keys, array $live, array $allowed, CarbonImmutable $now): array
    {
        return array_map(fn (string $k) => ['key' => $k, 'value' => $live[$k], 'money' => in_array($k, self::MONEY, true), 'href' => $this->href($k, $allowed, $now), 'hint' => isset(self::HINTS[$k]) ? $live[self::HINTS[$k]] : null], $keys);
    }

    /**
     * SQL condition (tables oi, o) for the test lines that wait at a stage, the same lines as the worklist filter of that name. The setting that decides
     * whether an uncollected test may be entered is read inside the statement, so it costs no query of its own.
     */
    private function waits(string $stage): string
    {
        $default = config('lab.defaults')['results.require_sample_collected'] ?? false ? 'true' : 'false';
        $status = match ($stage) {
            'to_verify' => "oi.status = 'resulted'",
            'to_approve' => "oi.status = 'verified'",
            default => "oi.status in ('pending','sample_collected','in_progress') and (oi.status <> 'pending' or coalesce((select nullif(s.value, 'null'::jsonb) from settings s where s.company_id = :c"
                ." and s.key = 'results.require_sample_collected' and (s.branch_id is null or s.branch_id = :current::uuid) order by s.branch_id is null limit 1), '{$default}'::jsonb) in ('false','0','\"\"','\"0\"'))",
        };

        return "{$status} and ".self::MY_LINES;
    }

    /**
     * The most urgent lines waiting at a stage, the top of the worklist or approval queue.
     *
     * @param  list<string>  $branchIds
     * @return list<object>
     */
    public function waiting(string $stage, string $company, array $branchIds, int $limit): array
    {
        [$sql, $bind] = $this->bind('select oi.id, oi.order_id, oi.tat_due_at, o.order_no, t.name as test, t.kind, p.name as patient from order_items oi'
            .' join orders o on o.company_id = oi.company_id and o.id = oi.order_id join patients p on p.company_id = o.company_id and p.id = o.patient_id'
            .' join tests t on t.company_id = oi.company_id and t.id = oi.test_id'
            ." where oi.company_id = :c and oi.item_type = 'test' and o.status <> 'cancelled' and {$this->waits($stage)} order by oi.tat_due_at nulls last limit {$limit}", $this->values($company, $branchIds));

        return DB::select($sql, $bind);
    }

    /**
     * @param  list<string>  $branchIds
     * @return array<string, ?string>
     */
    private function values(string $company, array $branchIds): array
    {
        return ['c' => $company, 'b' => '{'.implode(',', $branchIds).'}', 'current' => app(CurrentTenant::class)->branchId()];
    }

    /**
     * Every use of :c, :b ... gets its own name (PDO does not allow one named parameter twice); `::type` casts are left alone.
     *
     * @param  array<string, ?string>  $values
     * @return array{string, array<string, ?string>}
     */
    private function bind(string $sql, array $values): array
    {
        $bind = [];
        $sql = preg_replace_callback('/(?<!:):('.implode('|', array_keys($values)).')\b/', function (array $m) use (&$bind, $values) {
            $name = $m[1].count($bind);
            $bind[$name] = $values[$m[1]];

            return ':'.$name;
        }, $sql);

        return [(string) $sql, $bind];
    }

    /** @param  list<string>  $allowed */
    private function profile(array $allowed): string
    {
        $has = fn (string ...$p) => array_intersect($p, $allowed) !== [];

        return match (true) {
            $has('analytics.financial') && $has('results.view') && $has('users.view') => 'management',
            $has('results.verify', 'results.approve', 'imaging.verify', 'imaging.approve') => 'verifier',
            $has('analytics.financial', 'shifts.view_all') => 'accountant',
            $has('results.enter', 'imaging.enter') => 'technician',
            $has('orders.create') => 'reception',
            $has('samples.collect') => 'collector',
            $has('stock.view') => 'store',
            default => 'staff',
        };
    }

    /** @param  list<string>  $allowed */
    private function href(string $key, array $allowed, CarbonImmutable $now): ?string
    {
        $today = $now->toDateString();
        $reports = array_intersect(['reports.view', 'analytics.view'], $allowed) !== [];

        return match ($key) {
            'orders_today' => "/orders?filter[from]={$today}",
            'reports_pending' => '/orders?filter[open]=1',
            'collected_today' => match (true) {
                $reports => "/mis/daily-collection?from={$today}&to={$today}",
                in_array('shifts.view_all', $allowed, true) => '/billing/day-close',
                default => null,
            },
            'expenses_month' => "/finance/money?filter[kind]=expense&filter[status]=posted&filter[from]={$now->startOfMonth()->toDateString()}",
            'dues_total' => '/billing?filter[outstanding]=1',
            // the shift list is the cashiers' screen (shifts.open); the day-close sheet lists the open shifts for everyone else who may see them
            'open_shifts' => in_array('shifts.open', $allowed, true) ? '/billing/shifts?filter[status]=open' : '/billing/day-close',
            'to_collect' => '/samples?filter[waiting_collect]=1',
            'to_receive' => '/samples?filter[waiting_receive]=1',
            'to_enter' => '/worklist?filter[stage]=to_enter',
            'overdue' => '/worklist?filter[overdue]=1',
            'to_verify', 'to_approve' => "/approvals/queue?filter[stage]={$key}",
            'critical_calls' => '/lab/results?filter[pending_critical_call]=1',
            'issued_today' => "/reports?filter[from]={$today}&filter[status]=final",
            'appointments_today' => '/appointments?filter[today]=1',
            'no_shows_today' => '/appointments?filter[today]=1&filter[status]=no_show',
            'home_pending' => '/appointments/route-sheet',
            'transfers_incoming' => '/samples/transfers?filter[direction]=in&filter[status]=in_transit',
            'transfers_outgoing' => '/samples/transfers?filter[direction]=out&filter[status]=requested',
            'low_stock' => '/inventory?filter[low]=1',
            'expiring' => "/inventory/batches?filter[has_stock]=1&filter[expiry_to]={$now->addDays(30)->toDateString()}",
            'open_pos' => '/inventory/purchase-orders?filter[open]=1',
            'qc_attention' => '/qc',
            'repeat_tests_today' => $reports ? "/mis/repeat-tests?from={$today}&to={$today}" : null,
            default => null,
        };
    }

    private function sql(string $key): string
    {
        $line = "select count(*) from order_items oi join orders o on o.id = oi.order_id and o.company_id = oi.company_id where oi.company_id = :c and oi.item_type = 'test' and o.status <> 'cancelled' and ";
        $sample = "select count(*) from samples s where s.company_id = :c and (s.branch_id = any(:b::uuid[]) or s.id = any(array(select st.sample_id from sample_transfers st where st.company_id = :c and st.to_branch_id = any(:b::uuid[]) and st.status in ('in_transit','received'))))";
        $appointment = 'select count(*) from appointments a where a.company_id = :c and a.branch_id = any(:b::uuid[]) and a.appointment_date = :today';
        $open = "from invoices i where i.company_id = :c and i.branch_id = any(:b::uuid[]) and i.status in ('issued','partially_paid')";

        return match ($key) {
            'orders_today' => "select count(*) from orders o where o.company_id = :c and o.branch_id = any(:b::uuid[]) and o.ordered_at >= :since::timestamptz and o.status <> 'cancelled'",
            'patients_today' => "select count(distinct o.patient_id) from orders o where o.company_id = :c and o.branch_id = any(:b::uuid[]) and o.ordered_at >= :since::timestamptz and o.status <> 'cancelled'",
            'reports_pending' => "select count(*) from orders o where o.company_id = :c and o.branch_id = any(:b::uuid[]) and o.status in ('registered','sample_collected','in_progress')",
            'collected_today' => "select coalesce(sum(pm.amount), 0)::numeric(16,2) from payments pm where pm.company_id = :c and pm.branch_id = any(:b::uuid[]) and pm.status = 'posted' and pm.received_at >= :since::timestamptz",
            'billed_today' => "select coalesce(sum(i.total), 0)::numeric(16,2) from invoices i where i.company_id = :c and i.branch_id = any(:b::uuid[]) and i.status not in ('draft','void') and i.issued_at >= :since::timestamptz",
            'expenses_month' => "select coalesce(sum(f.amount), 0)::numeric(16,2) from finance_entries f where f.company_id = :c and f.branch_id = any(:b::uuid[]) and f.kind = 'expense' and f.status = 'posted' and f.entry_date >= :month::date",
            'dues_total' => "select coalesce(sum(i.balance), 0)::numeric(16,2) {$open}",
            'dues_overdue' => "select count(*) {$open} and ".Invoice::dueDaySql('i').' < :today::date',
            'open_shifts' => "select count(*) from cashier_shifts cs where cs.company_id = :c and cs.branch_id = any(:b::uuid[]) and cs.status = 'open'",
            'to_collect' => "{$sample} and s.status = 'pending'",
            'to_receive' => "{$sample} and s.status = 'collected'",
            'to_enter', 'to_verify', 'to_approve' => $line.$this->waits($key),
            'overdue' => $line."oi.status in ('pending','sample_collected','in_progress','resulted','verified') and oi.tat_due_at < now() and ".self::MY_LINES,
            'critical_calls' => 'select count(*) from results r join order_items oi on oi.id = r.order_item_id and oi.company_id = r.company_id join orders o on o.id = oi.order_id and o.company_id = oi.company_id where r.company_id = :c and o.branch_id = any(:b::uuid[]) and r.is_critical and r.critical_notified_at is null',
            'issued_today' => "select count(*) from reports rp join orders o on o.id = rp.order_id and o.company_id = rp.company_id where rp.company_id = :c and o.branch_id = any(:b::uuid[]) and rp.status = 'final' and rp.generated_at >= :since::timestamptz",
            'appointments_today' => "{$appointment} and a.status <> 'cancelled'",
            'no_shows_today' => "{$appointment} and a.status = 'no_show'",
            'home_pending' => "{$appointment} and a.type = 'home_collection' and a.status in ('requested','confirmed','reminded','rescheduled','dispatched')",
            // tubes on the road to a branch of mine (to receive) and tubes I still have to hand over (requested, not yet dispatched)
            'transfers_incoming' => "select count(*) from sample_transfers st where st.company_id = :c and st.to_branch_id = any(:b::uuid[]) and st.status = 'in_transit'",
            'transfers_outgoing' => "select count(*) from sample_transfers st where st.company_id = :c and st.from_branch_id = any(:b::uuid[]) and st.status = 'requested'",
            'low_stock' => 'select count(*) from (select i.id from items i left join stock_batches sb on sb.item_id = i.id and sb.branch_id = any(:b::uuid[]) and sb.is_quarantined = false and (sb.expiry_date is null or sb.expiry_date >= current_date) where i.company_id = :c and i.is_active and i.deleted_at is null group by i.id, i.reorder_level having coalesce(sum(sb.quantity_on_hand),0) <= i.reorder_level) x',
            'expiring' => "select count(*) from stock_batches sb where sb.company_id = :c and sb.branch_id = any(:b::uuid[]) and sb.quantity_on_hand > 0 and sb.expiry_date is not null and sb.expiry_date <= :today::date + interval '30 days'",
            'open_pos' => "select count(*) from purchase_orders po where po.company_id = :c and po.branch_id = any(:b::uuid[]) and po.status in ('draft','sent','partially_received')",
            'qc_attention' => "select count(*) from qc_runs q where q.company_id = :c and q.branch_id = any(:b::uuid[]) and q.status in ('warning','fail') and q.reviewed_at is null",
            // information only: today's lines that repeat a test the same patient already had inside that test's repeat window
            'repeat_tests_today' => 'select count(*) from order_items oi join orders o on o.id = oi.order_id and o.company_id = oi.company_id join tests t on t.id = oi.test_id where o.company_id = :c and o.branch_id = any(:b::uuid[]) and o.ordered_at >= :since::timestamptz'
                ." and o.status <> 'cancelled' and oi.status <> 'cancelled' and t.repeat_warning_days > 0 and exists (select 1 from order_items oi2 join orders o2 on o2.id = oi2.order_id where o2.company_id = o.company_id and o2.patient_id = o.patient_id and oi2.test_id = oi.test_id and o2.id <> o.id and o2.status <> 'cancelled' and oi2.status <> 'cancelled' and o2.ordered_at < o.ordered_at and o2.ordered_at >= o.ordered_at - make_interval(days => t.repeat_warning_days))",
        };
    }
}
