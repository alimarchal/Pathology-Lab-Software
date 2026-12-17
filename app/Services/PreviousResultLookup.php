<?php

namespace App\Services;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Delta-check support for the result sheet: the last released value of each parameter for a patient, in ONE query for the whole sheet.
 * Path: orders(patient, ordered_at DESC) -> order_items -> results(order_item_id, parameter_id), released rows only.
 */
class PreviousResultLookup
{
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
