<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Result\Report;
use App\Models\Result\ReportDelivery;
use App\Services\Reports\ReportAudit;
use App\Services\Reports\ReportLifecycleService;
use App\Services\Results\ResultHistoryService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A signed-in patient's own reports. PortalPatientScope (global scope on Report/Order) already limits every query to their patient;
 * released_at IS NOT NULL additionally hides reports the lab is holding back (unpaid, not yet released).
 */
class PortalReportController extends Controller
{
    /** Released reports, newest first, plus the same list grouped by visit: one bundle per order (a split visit has several reports). */
    public function index(): JsonResponse
    {
        $rows = Report::query()->whereNotNull('released_at')->whereIn('status', ['final', 'superseded'])->with('order:id,order_no,ordered_at')->orderByDesc('released_at')->limit(100)->get();
        $row = fn (Report $r) => [
            'id' => $r->id, 'report_no' => $r->report_no, 'order_no' => $r->order?->order_no, 'version' => $r->version, 'status' => $r->status, 'pages' => $r->page_count,
            'released_at' => $r->released_at?->toIso8601String(), 'is_current' => $r->status === 'final', 'group_key' => $r->group_key, 'group_label' => $r->group_label,
        ];

        $bundles = $rows->where('status', 'final')->groupBy('order_id')->map(fn ($g) => [
            'order_id' => $g->first()->order_id, 'order_no' => $g->first()->order?->order_no, 'date' => $g->first()->order?->ordered_at?->toIso8601String(),
            'reports' => $g->sortBy('report_no')->map($row)->values(),
        ])->sortByDesc('date')->values();

        return response()->json(['data' => $rows->map($row)->values(), 'bundles' => $bundles]);
    }

    /** Parameters of the signed-in patient that have a trend to draw (>= 2 values in released reports). */
    public function trends(CurrentTenant $tenant, ResultHistoryService $history): JsonResponse
    {
        $patientId = $tenant->portalPatientId();
        abort_if($patientId === null, 403);

        return response()->json(['data' => $history->trendable((string) $tenant->companyId(), $patientId, releasedOnly: true)]);
    }

    /** Chart data of one parameter: points oldest -> newest (released values only). */
    public function trend(Request $request, string $parameter, CurrentTenant $tenant, ResultHistoryService $history): JsonResponse
    {
        $patientId = $tenant->portalPatientId();
        abort_if($patientId === null, 403);

        $series = $history->series((string) $tenant->companyId(), $patientId, $parameter, min(20, max(1, (int) $request->integer('limit', 5))), releasedOnly: true);
        abort_if($series === null, 404);

        return response()->json(['data' => $series]);
    }

    public function pdf(string $labReport, ReportLifecycleService $lifecycle, ReportAudit $audit): Response
    {
        $r = Report::query()->whereNotNull('released_at')->whereIn('status', ['final', 'superseded'])->findOrFail($labReport);
        $bytes = $lifecycle->pdf($r);

        $d = new ReportDelivery(['report_id' => $r->getKey(), 'channel' => 'portal', 'mode' => 'link']);
        $d->forceFill(['status' => 'delivered', 'delivered_at' => now(), 'attempts' => 1, 'last_attempt_at' => now()])->save();
        $audit->custom((string) $r->company_id, null, 'report_downloaded_portal', $r->getMorphClass(), (string) $r->getKey());

        return ReportsController::pdfResponse($bytes, $r->report_no.'.pdf', true);
    }
}
