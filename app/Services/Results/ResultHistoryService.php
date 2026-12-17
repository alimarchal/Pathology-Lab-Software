<?php

namespace App\Services\Results;

use App\Services\PreviousResultLookup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Read-only trend data for ONE patient across every branch of their company: the patient-page history drawer (staff) and the portal trend chart.
 * Staff see every approved value; the portal ($releasedOnly) sees only values whose report the lab has released. Never crosses companies:
 * company_id is passed in and applied to every table by PreviousResultLookup.
 */
class ResultHistoryService
{
    public function __construct(private readonly PreviousResultLookup $lookup) {}

    /**
     * @return array{parameter: array<string, mixed>, points: list<array<string, mixed>>, reference: array{low: ?float, high: ?float}, direction: ?string}|null null = unknown parameter
     */
    public function series(string $companyId, string $patientId, string $parameterId, int $limit = PreviousResultLookup::HISTORY_LIMIT, bool $releasedOnly = false): ?array
    {
        $param = DB::table('test_parameters as tp')->join('tests as t', fn ($j) => $j->on('t.company_id', '=', 'tp.company_id')->on('t.id', '=', 'tp.test_id'))
            ->leftJoin('units as u', fn ($j) => $j->on('u.company_id', '=', 'tp.company_id')->on('u.id', '=', 'tp.unit_id'))
            ->where('tp.company_id', $companyId)->where('tp.id', $parameterId)->where('tp.kind', 'parameter')
            ->first(['tp.id', 'tp.name', 'tp.decimals', 'tp.result_type', 'u.code as unit', 't.name as test']);

        if ($param === null) {
            return null;
        }

        $rows = $this->lookup->historyForPatient($patientId, [$parameterId], null, $limit, null, $releasedOnly, $companyId)->get($parameterId, []);
        $points = [];

        foreach (array_reverse($rows) as $h) { // oldest -> newest: the order a chart wants
            $points[] = [
                'result_id' => $h->result_id, 'value' => $h->value_text ?? ($h->value_numeric === null ? null : (string) (float) $h->value_numeric),
                'numeric' => $h->value_numeric === null ? null : (float) $h->value_numeric, 'flag' => $h->flag, 'unit' => $h->unit ?? $param->unit,
                'date' => CarbonImmutable::parse($h->at)->toIso8601String(), 'order_no' => $h->order_no, 'branch' => $h->branch_name,
            ];
        }

        $newest = $rows[0] ?? null;
        $last = count($points) >= 2 ? $points[count($points) - 1]['numeric'] : null;
        $before = count($points) >= 2 ? $points[count($points) - 2]['numeric'] : null;

        return [
            'parameter' => ['id' => $param->id, 'name' => $param->name, 'test' => $param->test, 'unit' => $param->unit, 'decimals' => $param->decimals, 'result_type' => $param->result_type],
            'points' => $points,
            'reference' => ['low' => $newest?->ref_low === null ? null : (float) $newest->ref_low, 'high' => $newest?->ref_high === null ? null : (float) $newest->ref_high],
            'direction' => ResultComputer::direction($before, $last),
        ];
    }

    /**
     * Parameters of this patient that have at least two numeric approved values (something to draw), most recent first. One query.
     *
     * @return list<array<string, mixed>>
     */
    public function trendable(string $companyId, string $patientId, bool $releasedOnly = false, int $max = 60): array
    {
        $released = $releasedOnly ? ' AND EXISTS (SELECT 1 FROM report_items ri JOIN reports rp ON rp.company_id = ri.company_id AND rp.id = ri.report_id
                       WHERE ri.company_id = oi.company_id AND ri.order_item_id = oi.id AND rp.released_at IS NOT NULL AND rp.status IN (\'final\',\'superseded\'))' : '';

        $rows = DB::select(
            'SELECT tp.id, tp.name, u.code AS unit, t.name AS test, count(*) AS n, max(COALESCE(r.approved_at, r.entered_at)) AS last_at
             FROM results r
             JOIN order_items oi ON oi.company_id = r.company_id AND oi.id = r.order_item_id
             JOIN orders o ON o.company_id = oi.company_id AND o.id = oi.order_id
             JOIN test_parameters tp ON tp.company_id = r.company_id AND tp.id = r.parameter_id
             JOIN tests t ON t.company_id = tp.company_id AND t.id = tp.test_id
             LEFT JOIN units u ON u.company_id = tp.company_id AND u.id = tp.unit_id
             WHERE r.company_id = ? AND o.patient_id = ? AND r.status IN (\'approved\',\'amended\') AND r.value_numeric IS NOT NULL'.$released.'
             GROUP BY tp.id, tp.name, u.code, t.name
             HAVING count(*) >= 2
             ORDER BY max(COALESCE(r.approved_at, r.entered_at)) DESC, tp.name
             LIMIT '.(int) max(1, min(200, $max)),
            [$companyId, $patientId],
        );

        return array_map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'test' => $r->test, 'unit' => $r->unit, 'values' => (int) $r->n, 'last_at' => CarbonImmutable::parse($r->last_at)->toIso8601String()], $rows);
    }
}
