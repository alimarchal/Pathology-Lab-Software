<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Result\Report;
use App\Models\Result\ReportDelivery;
use App\Services\Reports\ReportAudit;
use App\Services\Reports\ReportLifecycleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * A signed-in patient's own reports. PortalPatientScope (global scope on Report/Order) already limits every query to their patient;
 * released_at IS NOT NULL additionally hides reports the lab is holding back (unpaid, not yet released).
 */
class PortalReportController extends Controller
{
    public function index(): JsonResponse
    {
        $rows = Report::query()->whereNotNull('released_at')->whereIn('status', ['final', 'superseded'])->with('order:id,order_no')->orderByDesc('released_at')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn (Report $r) => [
            'id' => $r->id, 'report_no' => $r->report_no, 'order_no' => $r->order?->order_no, 'version' => $r->version, 'status' => $r->status, 'pages' => $r->page_count,
            'released_at' => $r->released_at?->toIso8601String(), 'is_current' => $r->status === 'final',
        ])->values()]);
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
