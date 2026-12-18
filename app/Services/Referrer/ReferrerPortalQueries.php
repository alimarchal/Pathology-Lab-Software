<?php

namespace App\Services\Referrer;

use App\Models\Order\Order;
use App\Models\Result\Report;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Everything the doctor portal reads. Every query names the doctor's referrer id AND the company explicitly, on top of the data-layer scope
 * (PortalPatientScope behaves as a referrer filter for doctor logins): two independent guards, so one forgotten filter is never the only thing in the way.
 *
 * Report access rules for a doctor (all must hold): the report is the CURRENT final version (draft / superseded / cancelled never), it has been released
 * by the lab (unpaid reports stay held), the patient has not refused (patients.referrer_report_access = deny, or inherit with the company default = deny),
 * and no line of it is a confidential test.
 */
class ReferrerPortalQueries
{
    public const STAGES = ['booked', 'collected', 'processing', 'ready', 'cancelled'];

    /** Company default for "may the referring doctor open reports?" (settings key referrer_portal.reports_default). Default: allow. */
    public function reportsDefault(string $companyId): string
    {
        $v = DB::table('settings')->where('company_id', $companyId)->where('key', 'referrer_portal.reports_default')->whereNull('branch_id')->value('value');
        $v = $v === null ? null : json_decode((string) $v, true);

        return $v === 'deny' ? 'deny' : 'allow';
    }

    public function setReportsDefault(string $companyId, string $mode): void
    {
        $scope = DB::table('settings')->where('company_id', $companyId)->where('key', 'referrer_portal.reports_default')->whereNull('branch_id');

        if ($scope->exists()) {
            $scope->update(['value' => json_encode($mode), 'updated_at' => now()]);

            return;
        }

        DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'company_id' => $companyId, 'branch_id' => null, 'group' => 'referrer_portal', 'key' => 'referrer_portal.reports_default', 'value' => json_encode($mode), 'created_at' => now(), 'updated_at' => now()]);
    }

    private const STAGE_SQL = "CASE
        WHEN orders.status = 'cancelled' THEN 'cancelled'
        WHEN EXISTS (SELECT 1 FROM reports rp WHERE rp.company_id = orders.company_id AND rp.order_id = orders.id AND rp.status = 'final' AND rp.released_at IS NOT NULL) THEN 'ready'
        WHEN orders.status IN ('in_progress','completed') THEN 'processing'
        WHEN orders.status = 'sample_collected' OR EXISTS (SELECT 1 FROM samples s WHERE s.company_id = orders.company_id AND s.order_id = orders.id AND s.status IN ('collected','received')) THEN 'collected'
        ELSE 'booked' END";

    /** @return LengthAwarePaginator<int, object> orders of THIS doctor, newest first, with the patient's name / age / sex and the stage */
    public function orders(string $companyId, string $referrerId, ?string $stage = null, ?string $search = null, int $perPage = 15): LengthAwarePaginator
    {
        $q = Order::query()->where('orders.company_id', $companyId)->where('orders.referrer_id', $referrerId)
            ->join('patients as p', fn ($j) => $j->on('p.company_id', '=', 'orders.company_id')->on('p.id', '=', 'orders.patient_id'))
            ->select('orders.id', 'orders.order_no', 'orders.ordered_at', 'orders.priority', 'p.name as patient_name', 'p.sex', 'p.dob', 'p.mrn', 'p.referrer_report_access')
            ->selectRaw(self::STAGE_SQL.' AS stage')
            ->orderByDesc('orders.ordered_at')->orderByDesc('orders.id');

        if ($stage !== null && in_array($stage, self::STAGES, true)) {
            $q->whereRaw('('.self::STAGE_SQL.') = ?', [$stage]);
        }

        if ($search !== null && trim($search) !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($search))).'%';
            $q->where(fn ($w) => $w->whereRaw('lower(orders.order_no) LIKE ?', [$like])->orWhereRaw('lower(p.name) LIKE ?', [$like])->orWhereRaw('lower(p.mrn) LIKE ?', [$like]));
        }

        return $q->paginate($perPage)->withQueryString();
    }

    /**
     * Released current reports of the given orders with the decision "may this doctor open it?".
     *
     * @param  list<string>  $orderIds
     * @return array<string, list<array<string, mixed>>> order id => reports
     */
    public function reportsFor(string $companyId, string $referrerId, array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $default = $this->reportsDefault($companyId);
        $rows = DB::select(
            'SELECT r.id, r.order_id, r.report_no, r.version, r.released_at, r.group_label, p.referrer_report_access AS consent,
                    EXISTS (SELECT 1 FROM report_items ri JOIN order_items oi ON oi.company_id = ri.company_id AND oi.id = ri.order_item_id
                            JOIN tests t ON t.company_id = oi.company_id AND t.id = oi.test_id
                            WHERE ri.company_id = r.company_id AND ri.report_id = r.id AND t.is_confidential) AS confidential
             FROM reports r
             JOIN orders o ON o.company_id = r.company_id AND o.id = r.order_id
             JOIN patients p ON p.company_id = o.company_id AND p.id = o.patient_id
             WHERE r.company_id = ? AND o.referrer_id = ? AND r.status = \'final\' AND r.released_at IS NOT NULL AND r.order_id IN ('.implode(',', array_fill(0, count($orderIds), '?')).')
             ORDER BY r.report_no',
            [$companyId, $referrerId, ...$orderIds],
        );

        $out = [];

        foreach ($rows as $r) {
            $denied = ($r->consent === 'deny' || ($r->consent === 'inherit' && $default === 'deny')) ? 'consent' : ($r->confidential ? 'confidential' : null);
            $out[$r->order_id][] = [
                'id' => $r->id, 'report_no' => $r->report_no, 'version' => (int) $r->version, 'group_label' => $r->group_label,
                'released_at' => CarbonImmutable::parse($r->released_at)->toIso8601String(), 'can_download' => $denied === null, 'blocked_reason' => $denied,
            ];
        }

        return $out;
    }

    /** The report when THIS doctor may download it, else null (the controller answers 404 for both "not yours" and "not allowed": no existence oracle). */
    public function downloadable(string $companyId, string $referrerId, string $reportId): ?Report
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $reportId) !== 1) {
            return null;
        }

        $orderId = DB::table('reports')->where('company_id', $companyId)->where('id', $reportId)->value('order_id');

        if ($orderId === null) {
            return null;
        }

        $mine = $this->reportsFor($companyId, $referrerId, [$orderId])[$orderId] ?? [];

        foreach ($mine as $r) {
            if ($r['id'] === $reportId && $r['can_download']) {
                return Report::query()->where('company_id', $companyId)->where('status', 'final')->whereNotNull('released_at')->find($reportId);
            }
        }

        return null;
    }

    /** @return array<string, int> stage => orders, for this doctor, plus 'patients' (distinct) and 'total' */
    public function stageCounts(string $companyId, string $referrerId): array
    {
        $rows = Order::query()->where('orders.company_id', $companyId)->where('orders.referrer_id', $referrerId)->reorder()
            ->selectRaw(self::STAGE_SQL.' AS stage, count(*) AS n')->groupByRaw(self::STAGE_SQL)->get();
        $counts = array_fill_keys(self::STAGES, 0);

        foreach ($rows as $r) {
            $counts[$r->stage] = (int) $r->n;
        }

        $counts['total'] = array_sum($counts);
        $counts['patients'] = (int) DB::table('orders')->where('company_id', $companyId)->where('referrer_id', $referrerId)->distinct()->count('patient_id');

        return $counts;
    }

    /** @return list<array{month: string, orders: int, patients: int}> the last six months, oldest first (zero months included) */
    public function monthly(string $companyId, string $referrerId, string $timezone = 'UTC'): array
    {
        $from = CarbonImmutable::now($timezone)->startOfMonth()->subMonths(5);
        $rows = DB::select(
            "SELECT to_char(date_trunc('month', ordered_at AT TIME ZONE ?), 'YYYY-MM') AS m, count(*) AS orders, count(DISTINCT patient_id) AS patients
             FROM orders WHERE company_id = ? AND referrer_id = ? AND status <> 'cancelled' AND ordered_at >= ? GROUP BY 1",
            [$timezone, $companyId, $referrerId, $from->utc()],
        );
        $by = [];

        foreach ($rows as $r) {
            $by[$r->m] = $r;
        }

        $out = [];

        for ($i = 0; $i < 6; $i++) {
            $m = $from->addMonths($i)->format('Y-m');
            $out[] = ['month' => $m, 'orders' => (int) ($by[$m]->orders ?? 0), 'patients' => (int) ($by[$m]->patients ?? 0)];
        }

        return $out;
    }

    /**
     * Read-only commission summary from referrer_commissions: totals per status and the latest lines (order number, never a patient name).
     *
     * @return array{totals: array<string, string>, lines: list<array<string, mixed>>, payouts: list<array<string, mixed>>}
     */
    public function commissions(string $companyId, string $referrerId): array
    {
        $totals = ['accrued' => '0.00', 'approved' => '0.00', 'paid' => '0.00'];

        foreach (DB::select("SELECT status, sum(commission_amount) AS s FROM referrer_commissions WHERE company_id = ? AND referrer_id = ? AND status <> 'cancelled' GROUP BY status", [$companyId, $referrerId]) as $r) {
            $totals[$r->status] = number_format((float) $r->s, 2, '.', '');
        }

        $lines = DB::select(
            "SELECT rc.id, rc.status, rc.rate_type, rc.rate, rc.basis_amount, rc.commission_amount, rc.accrued_at, o.order_no
             FROM referrer_commissions rc
             JOIN invoice_items ii ON ii.company_id = rc.company_id AND ii.id = rc.invoice_item_id
             JOIN invoices i ON i.company_id = ii.company_id AND i.id = ii.invoice_id
             JOIN orders o ON o.company_id = i.company_id AND o.id = i.order_id AND o.referrer_id = rc.referrer_id
             WHERE rc.company_id = ? AND rc.referrer_id = ? AND rc.status <> 'cancelled'
             ORDER BY rc.accrued_at DESC, rc.id DESC LIMIT 50",
            [$companyId, $referrerId],
        );

        $payouts = DB::select(
            "SELECT payout_no, period_from, period_to, total_amount, paid_at FROM commission_payouts WHERE company_id = ? AND referrer_id = ? AND status = 'paid' ORDER BY paid_at DESC LIMIT 12",
            [$companyId, $referrerId],
        );

        return [
            'totals' => $totals,
            'lines' => array_map(fn ($l) => [
                'id' => $l->id, 'order_no' => $l->order_no, 'status' => $l->status, 'rate' => $l->rate_type === 'percent' ? rtrim(rtrim((string) $l->rate, '0'), '.').'%' : 'fixed',
                'basis' => $l->basis_amount, 'amount' => $l->commission_amount, 'accrued_at' => CarbonImmutable::parse($l->accrued_at)->toIso8601String(),
            ], $lines),
            'payouts' => array_map(fn ($p) => ['payout_no' => $p->payout_no, 'from' => $p->period_from, 'to' => $p->period_to, 'amount' => $p->total_amount, 'paid_at' => $p->paid_at === null ? null : CarbonImmutable::parse($p->paid_at)->toIso8601String()], $payouts),
        ];
    }
}
