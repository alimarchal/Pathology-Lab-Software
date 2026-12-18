<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Order\Order;
use App\Models\Result\Report;
use App\Models\Result\ReportDelivery;
use App\Services\Reports\ReportAudit;
use App\Services\Reports\ReportDataBuilder;
use App\Services\Reports\ReportLifecycleService;
use App\Services\Results\ResultHistoryService;
use App\Support\Reports\ParameterGlossary;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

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

    /**
     * The report on screen: every printed parameter with its value, unit, range, flag in words, previous value and earlier values for a small trend.
     * Built from the same approved results as the PDF (ReportDataBuilder), only for a released report of this patient. A superseded version shows no
     * numbers (the results were amended since): the page points to the current one. "What this means" comes from the static glossary and only while
     * the lab switched the smart page on.
     */
    public function show(string $labReport, ReportDataBuilder $builder, ReportLifecycleService $lifecycle, ReportAudit $audit): InertiaResponse
    {
        $r = Report::query()->whereNotNull('released_at')->whereIn('status', ['final', 'superseded'])->findOrFail($labReport);
        $base = ['id' => $r->id, 'report_no' => $r->report_no, 'version' => $r->version, 'status' => $r->status, 'released_at' => $r->released_at?->toIso8601String(), 'pdf' => route('portal.reports.pdf', $r->id)];

        if ($r->status !== 'final') {
            $current = Report::query()->whereNotNull('released_at')->where('status', 'final')->where('order_id', $r->order_id)->orderByDesc('version')->first(['id', 'report_no']);

            return Inertia::render('Portal/Report', ['report' => $base, 'sections' => [], 'smart' => false, 'current' => $current ? ['id' => $current->id, 'report_no' => $current->report_no] : null, 'lab' => null, 'order' => null]);
        }

        $order = Order::query()->findOrFail($r->order_id);
        $ids = $lifecycle->itemIdsOf($r);
        $doc = $builder->build($order, ['with_history' => true, 'status' => 'final', 'version' => $r->version, 'report_no' => $r->report_no] + ($ids === null ? [] : ['item_ids' => $ids]));
        $smart = (bool) ($doc['meta']['extras']['smart_page'] ?? false);

        $sections = [];

        foreach ($doc['sections'] as $sec) {
            $rows = [];

            foreach ($sec['rows'] ?? [] as $row) {
                if (($row['type'] ?? '') === 'heading') {
                    $rows[] = ['type' => 'heading', 'text' => (string) $row['text']];

                    continue;
                }

                if (($row['type'] ?? '') !== 'param') {
                    continue;
                }

                $gloss = $smart ? ParameterGlossary::find($row['code'] ?? null, $row['name'] ?? null) : null;
                $rows[] = [
                    'type' => 'param', 'name' => (string) $row['name'], 'value' => (string) $row['value'], 'unit' => (string) ($row['unit'] ?? ''), 'ref' => (string) ($row['ref'] ?? ''),
                    'flag' => (string) ($row['flag'] ?? 'normal'), 'numeric' => $row['numeric'] ?? null, 'low' => $row['low'] ?? null, 'high' => $row['high'] ?? null,
                    'prev' => $row['prev'] ?? null,
                    'history' => array_map(fn ($h) => ['value' => $h['value'], 'numeric' => $h['numeric'], 'date' => $h['date']], $row['history'] ?? []),
                    'meaning' => $gloss === null ? null : ['en' => $gloss['en'], 'ur' => $gloss['ur']],
                ];
            }

            if ($rows !== []) {
                $sections[] = ['title' => (string) ($sec['title'] ?? ''), 'rows' => $rows, 'text_only' => false];
            } elseif (($sec['layout'] ?? 'lab') !== 'lab' && ($sec['layout'] ?? '') !== 'semen') {
                $sections[] = ['title' => (string) ($sec['title'] ?? ''), 'rows' => [], 'text_only' => true]; // narrative / culture: read in the PDF
            }
        }

        $audit->custom((string) $r->company_id, null, 'report_viewed_portal', $r->getMorphClass(), (string) $r->getKey());

        return Inertia::render('Portal/Report', [
            'report' => $base, 'sections' => $sections, 'smart' => $smart, 'current' => null,
            'lab' => ['name' => $doc['lab']['name'], 'phone' => $doc['lab']['phone']],
            'order' => ['order_no' => $doc['order']['order_no'], 'registered_at' => $doc['order']['registered_at'], 'reported_at' => $doc['order']['reported_at']],
        ]);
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
