<?php

namespace App\Http\Controllers\Reports;

use App\Exceptions\ReportHeldException;
use App\Http\Controllers\Controller;
use App\Models\Order\Order;
use App\Models\Result\Report;
use App\Services\Reports\BrandingResolver;
use App\Services\Reports\ReportAudit;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportLifecycleService;
use App\Services\Reports\VerificationLinks;
use App\Support\Lab\LabDay;
use App\Support\Lab\LabSettings;
use App\Support\Perf\Pagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** Staff-facing reports: list, view, PDF, release, re-render, amend, QR link. Every lookup is tenant + branch scoped, so another lab's id is a plain 404. */
class ReportsController extends Controller
{
    public function __construct(private readonly ReportLifecycleService $lifecycle, private readonly VerificationLinks $links, private readonly ReportAudit $audit) {}

    /** Branch scope reaches reports through their order (reports have no branch column of their own). */
    public static function find(string $id): Report
    {
        return Report::query()->whereHas('order')->with('order:id,order_no,patient_id,branch_id')->findOrFail($id);
    }

    public function index(Request $request): JsonResponse
    {
        $query = QueryBuilder::for(Report::query()->whereHas('order')->with(['order:id,order_no,patient_id,branch_id', 'order.patient:id,name,mrn']))
            ->allowedFilters(
                AllowedFilter::exact('status'), AllowedFilter::exact('version'), AllowedFilter::exact('is_partial'), AllowedFilter::exact('order_id'), AllowedFilter::exact('group_key'), AllowedFilter::exact('department_id'),
                AllowedFilter::partial('report_no'),
                AllowedFilter::callback('order_no', fn ($q, $v) => $q->whereHas('order', fn ($o) => $o->where('order_no', 'ilike', '%'.addcslashes((string) $v, '%_\\').'%'))),
                AllowedFilter::callback('patient', fn ($q, $v) => $q->whereHas('order.patient', fn ($p) => $p->where('name', 'ilike', '%'.addcslashes((string) $v, '%_\\').'%')->orWhere('mrn', 'ilike', addcslashes((string) $v, '%_\\').'%'))),
                AllowedFilter::callback('released', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereNotNull('released_at') : $q->whereNull('released_at')),
                AllowedFilter::callback('held', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('status', 'final')->whereNull('released_at') : $q),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('generated_at', '>=', LabDay::start($v))),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('generated_at', '<', LabDay::after($v))),
            )
            ->allowedSorts('generated_at', 'report_no', 'status', 'version', 'released_at')
            ->defaultSort('-generated_at');

        $cap = [];
        $page = $query->paginate(min(100, max(1, (int) $request->integer('per_page', 25))), ['*'], 'page', null, Pagination::cappedTotal($query, $cap))->withQueryString();

        return response()->json([
            'data' => $page->getCollection()->map(fn (Report $r) => $this->row($r))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'total_capped' => $cap['capped'] ?? false],
        ]);
    }

    public function show(string $labReport): JsonResponse
    {
        $r = self::find($labReport);
        $this->audit->viewed($r);

        return response()->json(['data' => $this->row($r) + [
            'amendment_reason' => $r->amendment_reason, 'release_note' => $r->release_note,
            'verification_url' => $r->status === 'final' ? $this->links->verificationUrl($r) : null,
            'ai' => isset($r->ai_print['analysis_id']) && request()->user()->can('ai.review')
                ? ['analysis_id' => $r->ai_print['analysis_id'], 'language' => $r->ai_print['print_language'] ?? app(ReportEngine::class)->aiLanguage((string) $r->company_id)] : null,
            'bundle' => $this->bundle($r->order_id),
            'versions' => Report::query()->where('order_id', $r->order_id)->where('group_key', $r->group_key)->orderByDesc('version')->get(['id', 'version', 'status', 'report_no', 'generated_at'])->map(fn ($v) => ['id' => $v->id, 'version' => $v->version, 'status' => $v->status, 'report_no' => $v->report_no, 'generated_at' => $v->generated_at?->toIso8601String()]),
        ]]);
    }

    public function pdf(Request $request, string $labReport, bool $download = false): Response|JsonResponse
    {
        $r = self::find($labReport);

        if ($r->status === 'final' && $r->released_at === null && ! $request->user()->can('reports.sign')) {
            return $this->held($r);
        }

        $bytes = $this->lifecycle->pdf($r, $this->colourMode($request, $download));
        $this->audit->custom((string) $r->company_id, (string) $r->order->branch_id, $download ? 'report_downloaded' : 'report_viewed', $r->getMorphClass(), (string) $r->getKey());

        return $this->pdfResponse($bytes, $r->report_no.'.pdf', $download);
    }

    /**
     * Colour or mono for this request. An explicit `colour_mode` (colour|mono) always wins; `for=print` (the Print buttons) falls back to the lab
     * setting `print.colour_mode`; everything else (view, Download, WhatsApp / e-mail) renders colour.
     */
    private function colourMode(Request $request, bool $download): string
    {
        $data = $request->validate(['colour_mode' => ['sometimes', 'string', Rule::in(BrandingResolver::COLOUR_MODES)], 'for' => ['sometimes', 'string', Rule::in(['print', 'view', 'download'])]]);

        if (isset($data['colour_mode'])) {
            return $data['colour_mode'];
        }

        if (($data['for'] ?? null) === 'print' && ! $download) {
            $lab = LabSettings::get('print.colour_mode', 'colour');

            return in_array($lab, BrandingResolver::COLOUR_MODES, true) ? $lab : 'colour';
        }

        return 'colour';
    }

    public function download(Request $request, string $labReport): Response|JsonResponse
    {
        return $this->pdf($request, $labReport, true);
    }

    public function regenerate(string $labReport): JsonResponse
    {
        $r = self::find($labReport);

        try {
            $this->lifecycle->regenerate($r);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'not_renderable'], 422);
        }

        return response()->json(['data' => $this->row($r->refresh())]);
    }

    public function release(Request $request, string $labReport): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $r = self::find($labReport);

        try {
            $this->lifecycle->release($r, $request->user(), $data['reason'] ?? null);
        } catch (ReportHeldException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'report_held_unpaid', 'balance' => $e->balance], 409);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'not_releasable'], 422);
        }

        return response()->json(['data' => $this->row($r->refresh())]);
    }

    /** Draft PDF of what would be printed right now (unapproved rows included, marked PRELIMINARY). Never stored. */
    public function preview(Request $request, string $order): Response
    {
        $o = Order::query()->findOrFail($order);

        try {
            $bytes = $this->lifecycle->preview($o, $request->query('group'), $this->colourMode($request, false));
        } catch (InvalidArgumentException $e) {
            abort(404, $e->getMessage());
        }

        $this->audit->custom((string) $o->company_id, (string) $o->branch_id, 'report_previewed', $o->getMorphClass(), (string) $o->getKey());

        return $this->pdfResponse($bytes, 'preview-'.$o->order_no.'.pdf', false);
    }

    /** The printed reports this visit produces (one per report group) and the state of each. */
    public function groups(string $order): JsonResponse
    {
        $groups = $this->lifecycle->groupsOverview(Order::query()->findOrFail($order));
        $ids = array_values(array_filter(array_column($groups, 'report_id')));
        $reports = $ids === [] ? collect() : Report::query()->whereIn('id', $ids)->get()->keyBy('id');
        $signers = $this->signersOf($ids);

        // added fields on top of the existing ones: status, signers, urls (null while the group has no final report yet)
        return response()->json(['data' => array_map(fn (array $g) => $g + [
            'status' => $g['report_id'] ? $reports[$g['report_id']]->status : null,
            'signers' => $g['report_id'] ? ($signers[$g['report_id']] ?? []) : [],
            'urls' => $g['report_id'] ? $this->urls($g['report_id']) : null,
        ], $groups)]);
    }

    /** Every current (final) report of an order, one entry per test / department / combined report, with signers and view / print / download urls. */
    private function bundle(string $orderId): array
    {
        $rows = Report::query()->where('order_id', $orderId)->where('status', 'final')->orderBy('report_no')->get(['id', 'report_no', 'group_key', 'group_label', 'released_at', 'is_partial', 'page_count', 'status', 'version']);
        $signers = $this->signersOf($rows->pluck('id')->all());

        return $rows->map(fn ($b) => [
            'id' => $b->id, 'report_no' => $b->report_no, 'group_key' => $b->group_key, 'group_label' => $b->group_label, 'released' => $b->released_at !== null, 'is_partial' => (bool) $b->is_partial, 'pages' => $b->page_count,
            'status' => $b->status, 'version' => $b->version, 'signers' => $signers[$b->id] ?? [], 'urls' => $this->urls($b->id),
        ])->all();
    }

    /** @return array{view: string, print: string, download: string} */
    private function urls(string $reportId): array
    {
        return [
            'view' => route('reports.pdf', ['labReport' => $reportId]), 'print' => route('reports.pdf', ['labReport' => $reportId, 'for' => 'print']),
            'download' => route('reports.download', ['labReport' => $reportId]),
        ];
    }

    /**
     * @param  list<string>  $reportIds
     * @return array<string, list<string>> report id => signer names in print order
     */
    private function signersOf(array $reportIds): array
    {
        if ($reportIds === []) {
            return [];
        }

        return DB::table('report_signers')->forCompany()->whereIn('report_id', $reportIds)->orderBy('sort_order')->get(['report_id', 'signer_name'])->groupBy('report_id')->map(fn ($g) => $g->pluck('signer_name')->all())->all();
    }

    /**
     * Render + store a new version for every report group of the order that has approved results (`groups` limits it to some, `only_changed`
     * skips groups whose final report is up to date). `data` is the first report, `reports` all of them.
     */
    public function generate(Request $request, string $order): JsonResponse
    {
        $data = $request->validate([
            'amendment_reason' => ['nullable', 'string', 'min:5', 'max:500'], 'is_partial' => ['nullable', 'boolean'], 'only_changed' => ['nullable', 'boolean'],
            'groups' => ['nullable', 'array', 'max:50'], 'groups.*' => ['string', 'max:80', 'regex:/^(all|(dept|item):[0-9a-f-]{36})$/'],
        ]);
        $o = Order::query()->findOrFail($order);

        try {
            $made = $this->lifecycle->finalizeAll($o, $request->user(), array_filter($data, fn ($v) => $v !== null));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'cannot_generate'], 422);
        }

        return response()->json(['data' => $this->row($made[0]), 'reports' => array_map(fn (Report $r) => $this->row($r), $made)], 201);
    }

    /** New QR / link (the old one stops working: use after a leak). */
    public function reissueLink(Request $request, string $labReport): JsonResponse
    {
        $r = self::find($labReport);
        abort_unless($r->status === 'final', 422, 'Only the current version has a verification link.');

        return response()->json(['data' => ['verification_url' => $this->links->reissue($r, $request->user())]]);
    }

    private function held(Report $r): JsonResponse
    {
        return response()->json(['message' => 'This report is held until the invoice is paid.', 'code' => 'report_held_unpaid'], 409);
    }

    public static function pdfResponse(string $bytes, string $name, bool $download): Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($download ? 'attachment' : 'inline').'; filename="'.preg_replace('/[^A-Za-z0-9._-]/', '_', $name).'"',
            'Cache-Control' => 'private, no-store, max-age=0', 'Pragma' => 'no-cache', 'X-Content-Type-Options' => 'nosniff', 'Content-Length' => (string) strlen($bytes),
        ]);
    }

    /** @return array<string, mixed> */
    private function row(Report $r): array
    {
        return [
            'id' => $r->id, 'report_no' => $r->report_no, 'group_key' => $r->group_key, 'group_label' => $r->group_label, 'department_id' => $r->department_id, 'order_id' => $r->order_id, 'order_no' => $r->order?->order_no, 'version' => $r->version, 'status' => $r->status,
            'is_partial' => (bool) $r->is_partial, 'pages' => $r->page_count, 'generated_at' => $r->generated_at?->toIso8601String(),
            'released_at' => $r->released_at?->toIso8601String(), 'released_unpaid' => (bool) $r->released_unpaid, 'held' => $r->status === 'final' && $r->released_at === null, 'urls' => $this->urls($r->id),
            'patient' => $r->relationLoaded('order') && $r->order->relationLoaded('patient') ? ['id' => $r->order->patient?->id, 'name' => $r->order->patient?->name, 'mrn' => $r->order->patient?->mrn] : null,
        ];
    }
}
