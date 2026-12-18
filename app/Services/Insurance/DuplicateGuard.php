<?php

namespace App\Services\Insurance;

use App\Models\Insurance\Claim;
use Illuminate\Support\Facades\DB;

/**
 * Duplicate-claim guard, second layer. The database already refuses two live claims for one order and one claim line on two claims; this catches the
 * human mistake: the same member, the same day, the same test billed on another order (a re-registration, an order entered twice).
 */
class DuplicateGuard
{
    /** @return list<array{claim_no: string, status: string, order_no: string, tests: list<string>}> */
    public function suspects(Claim $claim): array
    {
        $mine = DB::table('claim_lines as cl')->join('order_coverage_lines as ocl', fn ($j) => $j->on('ocl.id', '=', 'cl.order_coverage_line_id')->on('ocl.company_id', '=', 'cl.company_id'))
            ->where('cl.company_id', $claim->company_id)->where('cl.claim_id', $claim->id)->get(['ocl.test_id', 'ocl.package_id']);
        if ($mine->isEmpty()) {
            return [];
        }

        $tests = $mine->pluck('test_id')->filter()->values()->all();
        $packages = $mine->pluck('package_id')->filter()->values()->all();

        $rows = DB::table('claims as c')
            ->join('claim_lines as cl', fn ($j) => $j->on('cl.claim_id', '=', 'c.id')->on('cl.company_id', '=', 'c.company_id'))
            ->join('order_coverage_lines as ocl', fn ($j) => $j->on('ocl.id', '=', 'cl.order_coverage_line_id')->on('ocl.company_id', '=', 'cl.company_id'))
            ->join('order_coverages as oc', fn ($j) => $j->on('oc.id', '=', 'c.order_coverage_id')->on('oc.company_id', '=', 'c.company_id'))
            ->join('orders as o', fn ($j) => $j->on('o.id', '=', 'oc.order_id')->on('o.company_id', '=', 'oc.company_id'))
            ->where('c.company_id', $claim->company_id)->where('c.id', '<>', $claim->id)->whereNotIn('c.status', ['draft', 'cancelled'])
            ->where('c.patient_coverage_id', $claim->patient_coverage_id)->where('c.service_date', $claim->service_date->toDateString())
            ->where(fn ($q) => $q->whereIn('ocl.test_id', $tests ?: [null])->orWhereIn('ocl.package_id', $packages ?: [null]))
            ->get(['c.claim_no', 'c.status', 'o.order_no', 'cl.description']);

        return $rows->groupBy('claim_no')->map(fn ($g, $no) => ['claim_no' => $no, 'status' => $g->first()->status, 'order_no' => $g->first()->order_no, 'tests' => $g->pluck('description')->all()])->values()->all();
    }
}
