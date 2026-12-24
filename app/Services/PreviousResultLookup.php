<?php

namespace App\Services;

use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Delta-check support for the result sheet: the last released value of each parameter for a patient, in ONE query for the whole sheet.
 * Path: orders(patient, ordered_at DESC) -> order_items -> results(order_item_id, parameter_id), released rows only.
 */
class PreviousResultLookup
{
    public const HISTORY_LIMIT = 5;

    /**
     * @param  list<string>  $parameterIds
     * @param  string|null  $excludeOrderId  the order being resulted right now
     * @return Collection<string, object> parameter_id => {result_id, value_numeric, value_text, flag, released_at}
     */
    public function forPatient(string $patientId, array $parameterIds, ?string $excludeOrderId = null): Collection
    {
        $companyId = app(CurrentTenant::class)->companyId();

        if ($companyId === null || $parameterIds === []) {
            return collect();
        }

        $rows = DB::table('results as r')
            ->join('order_items as oi', 'oi.id', '=', 'r.order_item_id')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->where('r.company_id', $companyId)
            ->where('o.company_id', $companyId)
            ->where('o.patient_id', $patientId)
            ->whereIn('r.parameter_id', $parameterIds)
            ->whereIn('r.status', ['approved', 'amended'])
            ->when($excludeOrderId, fn ($q) => $q->where('o.id', '<>', $excludeOrderId))
            ->orderBy('r.parameter_id')
            ->orderByDesc('o.ordered_at')
            ->orderByDesc('r.entered_at')
            ->distinct('r.parameter_id') // PostgreSQL DISTINCT ON (parameter_id): the first row of each group after the ORDER BY
            ->select('r.parameter_id', 'r.id as result_id', 'r.value_numeric', 'r.value_text', 'r.flag', 'r.approved_at as released_at')
            ->get();

        return $rows->keyBy('parameter_id');
    }

    /**
     * Result history for the trend views: the last $limit approved values of each parameter for ONE patient, newest first, in one query
     * (window function, no per-parameter loop). A patient belongs to the company, so every branch of the company counts and no other company
     * ever does (company_id is on every joined table). Same ordering as forPatient(), so history[0] is always the "previous" value.
     *
     * @param  list<string>  $parameterIds
     * @param  string|null  $excludeOrderId  the order being resulted / printed right now
     * @param  CarbonInterface|null  $before  only orders registered before this moment (a printed report must not change when newer results arrive)
     * @param  bool  $releasedOnly  only values whose report the lab has released (patient portal, printed reports); staff screens pass false
     * @return Collection<string, list<object>> parameter_id => rows {result_id, value_numeric, value_text, flag, unit, released_at, at, order_id, order_no, branch_id, branch_name}
     */
    public function historyForPatient(string $patientId, array $parameterIds, ?string $excludeOrderId = null, int $limit = self::HISTORY_LIMIT, ?CarbonInterface $before = null, bool $releasedOnly = false, ?string $companyId = null): Collection
    {
        $companyId ??= app(CurrentTenant::class)->companyId();
        $limit = max(1, min(50, $limit));

        if ($companyId === null || $parameterIds === []) {
            return collect();
        }

        $inner = DB::table('results as r')
            ->join('order_items as oi', fn ($j) => $j->on('oi.company_id', '=', 'r.company_id')->on('oi.id', '=', 'r.order_item_id'))
            ->join('orders as o', fn ($j) => $j->on('o.company_id', '=', 'oi.company_id')->on('o.id', '=', 'oi.order_id'))
            ->leftJoin('branches as b', fn ($j) => $j->on('b.company_id', '=', 'o.company_id')->on('b.id', '=', 'o.branch_id'))
            ->where('r.company_id', $companyId)
            ->where('o.patient_id', $patientId)
            ->whereIn('r.parameter_id', $parameterIds)
            ->whereIn('r.status', ['approved', 'amended'])
            ->when($excludeOrderId, fn ($q) => $q->where('o.id', '<>', $excludeOrderId))
            ->when($before, fn ($q) => $q->where('o.ordered_at', '<', $before))
            ->when($releasedOnly, fn ($q) => $q->whereExists(fn ($e) => $e->selectRaw('1')->from('report_items as ri')
                ->join('reports as rp', fn ($j) => $j->on('rp.company_id', '=', 'ri.company_id')->on('rp.id', '=', 'ri.report_id'))
                ->whereColumn('ri.company_id', 'oi.company_id')->whereColumn('ri.order_item_id', 'oi.id')
                ->whereNotNull('rp.released_at')->whereIn('rp.status', ['final', 'superseded'])))
            ->selectRaw('r.parameter_id, r.id as result_id, r.value_numeric, r.value_text, r.flag, r.unit_snapshot as unit, r.ref_low, r.ref_high, r.approved_at as released_at,
                COALESCE(r.approved_at, r.entered_at) as at, o.id as order_id, o.ordered_at, o.order_no, o.branch_id, b.name as branch_name,
                row_number() OVER (PARTITION BY r.parameter_id ORDER BY o.ordered_at DESC, r.entered_at DESC, r.id DESC) AS rn');

        return DB::query()->fromSub($inner, 'h')->where('rn', '<=', $limit)->orderBy('parameter_id')->orderBy('rn')
            ->get()->groupBy('parameter_id')->map(fn ($g) => $g->values()->all());
    }

    /** Percent change from the previous value; null when there is nothing numeric to compare (or the previous value is zero). */
    public static function deltaPercent(?float $previous, ?float $current): ?float
    {
        if ($previous === null || $current === null || $previous == 0.0) {
            return null;
        }

        return round(($current - $previous) / abs($previous) * 100, 2);
    }

    public static function exceedsDelta(?float $deltaPercent, ?float $threshold = null): bool
    {
        $threshold ??= (float) config('lab.delta_check_percent', 50);

        return $deltaPercent !== null && abs($deltaPercent) > $threshold;
    }
}
