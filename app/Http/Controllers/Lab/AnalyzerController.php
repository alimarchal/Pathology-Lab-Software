<?php

namespace App\Http\Controllers\Lab;

use App\Http\Requests\Lab\AnalyzerAcceptRequest;
use App\Http\Requests\Lab\AnalyzerImageRequest;
use App\Http\Requests\Lab\ConflictResolveRequest;
use App\Http\Requests\Lab\CsvImportRequest;
use App\Http\Requests\Lab\ReasonRequest;
use App\Models\Inventory\Instrument;
use App\Models\Platform\Attachment;
use App\Models\Result\AnalyzerImage;
use App\Models\Result\AnalyzerMessage;
use App\Models\Result\AnalyzerReviewItem;
use App\Models\Result\ResultConflict;
use App\Services\Analyzer\AnalyzerIngestionService;
use App\Services\Analyzer\AnalyzerParseException;
use App\Services\Analyzer\Images\AnalyzerImageService;
use App\Services\Results\ResultConflictService;
use App\Services\Storage\AttachmentService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class AnalyzerController extends LabController
{
    public function __construct(private AnalyzerIngestionService $ingestion, private AnalyzerImageService $images, private ResultConflictService $conflicts, private AttachmentService $files) {}

    /** POST /api/v1/analyzer/messages: signed machine endpoint (see VerifyAnalyzerSignature). The raw body is the HL7 / ASTM / CSV message. */
    public function receive(Request $request): JsonResponse
    {
        /** @var Instrument $instrument */
        $instrument = $request->attributes->get('analyzer_instrument');

        try {
            $r = $this->ingestion->ingest($instrument, $request->getContent());
        } catch (AnalyzerParseException $e) {
            return response()->json(['error' => ['code' => 'unprocessable_message', 'message' => $e->getMessage()]], 422);
        }

        return response()->json(['data' => $r], $r['duplicate'] ? 200 : 202);
    }

    public function messages(Request $request): Response|JsonResponse
    {
        $this->allow('viewAny', AnalyzerMessage::class);

        $list = QueryBuilder::for(AnalyzerMessage::query())
            ->allowedFilters(
                AllowedFilter::exact('instrument_id'), AllowedFilter::exact('status'), AllowedFilter::exact('protocol'), AllowedFilter::exact('sample_barcode'), AllowedFilter::exact('run_id'), AllowedFilter::exact('branch_id'), AllowedFilter::partial('external_message_id'),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('received_at', '>=', $v)),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('received_at', '<', Carbon::parse($v)->addDay()->startOfDay())),
                AllowedFilter::callback('has_queued', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('results_queued', '>', 0) : $q),
            )
            ->allowedSorts('received_at', 'status', 'results_created', 'results_queued')->defaultSort('-received_at')
            ->paginate($this->perPage($request))->withQueryString();

        return $this->page($request, 'Lab/Analyzer/Messages', ['messages' => $list, 'filters' => $request->query('filter', [])]);
    }

    public function queue(Request $request): Response|JsonResponse
    {
        $this->allow('viewAny', AnalyzerReviewItem::class);

        $list = QueryBuilder::for(AnalyzerReviewItem::query()->select('analyzer_review_queue.*')
            ->selectRaw('(SELECT i.name FROM instruments i WHERE i.id = analyzer_review_queue.instrument_id) AS instrument')
            ->selectRaw('COALESCE((SELECT s.barcode FROM samples s WHERE s.id = analyzer_review_queue.sample_id), (SELECT m.sample_barcode FROM analyzer_messages m WHERE m.id = analyzer_review_queue.analyzer_message_id)) AS barcode')
            ->selectRaw('(SELECT p.name FROM test_parameters p WHERE p.id = analyzer_review_queue.parameter_id) AS parameter_name'))
            ->allowedFilters(
                AllowedFilter::exact('status'), AllowedFilter::exact('reason'), AllowedFilter::exact('instrument_id'), AllowedFilter::exact('sample_id'), AllowedFilter::exact('parameter_id'), AllowedFilter::exact('analyzer_message_id'),
                AllowedFilter::partial('analyzer_code'), AllowedFilter::exact('branch_id'),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('created_at', '>=', $v)),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('created_at', '<', Carbon::parse($v)->addDay()->startOfDay())),
            )
            ->allowedSorts('created_at', 'reason', 'status')->defaultSort('created_at')
            ->paginate($this->perPage($request))->withQueryString();

        return $this->page($request, 'Lab/Analyzer/Queue', ['items' => $list, 'filters' => $request->query('filter', [])]);
    }

    /** Typeahead for mapping an unknown analyzer code to a catalog parameter. */
    public function parameters(Request $request): JsonResponse
    {
        $this->allow('viewAny', AnalyzerReviewItem::class);
        $q = trim((string) $request->query('q', ''));
        abort_if(mb_strlen($q) < 2, 422, 'Type at least 2 characters.');
        $like = '%'.addcslashes($q, '%_\\').'%';
        $rows = DB::table('test_parameters as p')->join('tests as t', 't.id', '=', 'p.test_id')
            ->where('p.company_id', app(CurrentTenant::class)->companyId())->whereNull('p.deleted_at')->where('p.kind', 'parameter')
            ->where(fn ($w) => $w->where('p.name', 'ilike', $like)->orWhere('p.code', 'ilike', $like))
            ->orderBy('p.name')->limit(15)->get(['p.id', 'p.name', 'p.code', 't.name as test']);

        return response()->json(['data' => $rows]);
    }

    public function accept(AnalyzerAcceptRequest $request, string $item): JsonResponse|RedirectResponse
    {
        $model = AnalyzerReviewItem::query()->findOrFail($item);
        $this->allow('review', $model);
        $d = $request->validated();
        $r = $this->ingestion->accept($model, $request->user(), $d['parameter_id'] ?? null, $d['order_item_id'] ?? null, $d['value'] ?? null, (bool) ($d['remember_mapping'] ?? false));

        $conflict = ResultConflict::query()->where('result_id', $r->id)->where('status', 'pending')->exists();

        return $this->done($request, $conflict ? 'Both values are kept: choose which one stands on the result sheet.' : 'Value accepted.', ['result_id' => $r->id, 'status' => $r->status, 'conflict' => $conflict]);
    }

    public function reject(ReasonRequest $request, string $item): JsonResponse|RedirectResponse
    {
        $model = AnalyzerReviewItem::query()->findOrFail($item);
        $this->allow('review', $model);

        return $this->done($request, 'Value rejected.', $this->ingestion->reject($model, $request->user(), $request->validated('reason'))->only(['id', 'status']));
    }

    /** CSV fallback for instruments without an interface: `barcode,code,value[,unit,flag,run_id]`. */
    public function importCsv(CsvImportRequest $request): JsonResponse|RedirectResponse
    {
        $this->allow('review', AnalyzerMessage::class);
        $instrument = Instrument::query()->where('is_active', true)->findOrFail($request->validated('instrument_id'));

        try {
            $r = $this->ingestion->ingest($instrument, (string) file_get_contents($request->file('file')->getRealPath()), 'file', true);
        } catch (AnalyzerParseException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['file' => [$e->getMessage()]]], 422);
        }

        return $this->done($request, 'CSV imported.', $r, 201);
    }

    // ---- message detail, re-processing ------------------------------------------------------------------------------------------------------

    /** One logged message: what the instrument sent (pictures replaced by a placeholder), what became of it, its pictures. */
    public function message(Request $request, string $message): JsonResponse
    {
        $this->allow('viewAny', AnalyzerMessage::class);
        $m = AnalyzerMessage::query()->with('instrument:id,name,code,analyzer_mode')->findOrFail($message);
        $user = $request->user();
        $images = AnalyzerImage::query()->where('analyzer_message_id', $m->id)->orderBy('sort_order')->get();
        $attachments = Attachment::query()->whereIn('id', $images->pluck('attachment_id'))->where('status', 'ready')->get()->keyBy('id');
        $payload = (string) $m->payload;

        return response()->json(['data' => [
            'id' => $m->id, 'instrument' => $m->instrument?->name, 'protocol' => $m->protocol, 'status' => $m->status, 'mode_applied' => $m->mode_applied, 'sample_barcode' => $m->sample_barcode, 'run_id' => $m->run_id,
            'results_created' => $m->results_created, 'results_queued' => $m->results_queued, 'images_stored' => $m->images_stored, 'images_rejected' => $m->images_rejected, 'error' => $m->error,
            'received_at' => $m->received_at?->toIso8601String(), 'payload' => mb_substr($payload, 0, 20000), 'payload_truncated' => mb_strlen($payload) > 20000,
            'can_reprocess' => $m->mode_applied === 'manual_only' && $m->results_created + $m->results_queued === 0 && $user->can('analyzer.review'),
            'images' => $images->filter(fn ($i) => $attachments->has($i->attachment_id))->map(fn (AnalyzerImage $i) => [
                'id' => $i->id, 'kind' => $i->kind, 'label' => $i->label, 'match_status' => $i->match_status, 'barcode' => $i->barcode_hint, 'print_on_report' => $i->print_on_report,
                'thumb_url' => $this->files->signedUrl($attachments[$i->attachment_id], $user, true)['url'], 'url' => $this->files->signedUrl($attachments[$i->attachment_id], $user)['url'],
            ])->values(),
        ]]);
    }

    /** A message logged under manual_only is pushed to the review queue by a person. */
    public function reprocess(Request $request, string $message): JsonResponse|RedirectResponse
    {
        $m = AnalyzerMessage::query()->findOrFail($message);
        $this->allow('review', $m);
        $r = $this->ingestion->reprocessAsReview($m, $request->user());

        return $this->done($request, 'Sent to the review queue.', $r);
    }

    // ---- pictures ----------------------------------------------------------------------------------------------------------------------------------

    /** Pictures list (default: pictures that matched no order yet), with signed thumbnail links. */
    public function images(Request $request): JsonResponse
    {
        $this->allow('viewAny', AnalyzerMessage::class);
        $user = $request->user();
        $list = QueryBuilder::for(AnalyzerImage::query())
            ->allowedFilters(AllowedFilter::exact('match_status'), AllowedFilter::exact('instrument_id'), AllowedFilter::exact('kind'), AllowedFilter::exact('order_id'), AllowedFilter::exact('order_item_id'), AllowedFilter::exact('analyzer_message_id'), AllowedFilter::partial('barcode_hint'), AllowedFilter::exact('print_on_report'))
            ->allowedSorts('created_at', 'kind')->defaultSort('-created_at')->paginate($this->perPage($request))->withQueryString();
        $attachments = Attachment::query()->whereIn('id', $list->pluck('attachment_id'))->where('status', 'ready')->get()->keyBy('id');
        $list->through(fn (AnalyzerImage $i) => [
            'id' => $i->id, 'kind' => $i->kind, 'label' => $i->label, 'match_status' => $i->match_status, 'barcode' => $i->barcode_hint, 'print_on_report' => $i->print_on_report, 'order_id' => $i->order_id,
            'created_at' => $i->created_at?->toIso8601String(), 'instrument_id' => $i->instrument_id,
            'thumb_url' => $attachments->has($i->attachment_id) ? $this->files->signedUrl($attachments[$i->attachment_id], $user, true)['url'] : null,
            'url' => $attachments->has($i->attachment_id) ? $this->files->signedUrl($attachments[$i->attachment_id], $user)['url'] : null,
        ]);

        return response()->json($list);
    }

    /** Print-on-report toggle, kind / label correction, or linking an unmatched picture to an order. */
    public function updateImage(AnalyzerImageRequest $request, string $image): JsonResponse
    {
        $row = AnalyzerImage::query()->findOrFail($image);
        $user = $request->user();
        abort_unless($user->can('analyzer.review') || $user->can('results.enter') || $user->can('results.verify'), 403);
        $d = $request->validated();

        if (isset($d['order_id'])) {
            $this->allow('review', AnalyzerMessage::class);
            $row = $this->images->link($row, $d['order_id'], $d['order_item_id'] ?? null, $user);
        }
        $edit = array_intersect_key($d, ['kind' => 1, 'label' => 1]);
        if ($edit !== []) {
            $row->forceFill($edit)->save();
        }
        if (isset($d['print_on_report'])) {
            $row = $this->images->setPrint($row, (bool) $d['print_on_report'], $user);
        }

        return response()->json(['message' => 'Picture saved.', 'data' => ['id' => $row->id, 'print_on_report' => $row->print_on_report, 'match_status' => $row->match_status, 'kind' => $row->kind]]);
    }

    public function destroyImage(Request $request, string $image): JsonResponse
    {
        $row = AnalyzerImage::query()->findOrFail($image);
        $this->allow('review', AnalyzerMessage::class);
        $this->images->destroy($row, $request->user());

        return response()->json(['message' => 'Picture deleted.']);
    }

    /** Find the order a picture or an unmatched value belongs to: by order number or sample barcode, with its test lines. */
    public function orderLookup(Request $request): JsonResponse
    {
        $this->allow('viewAny', AnalyzerReviewItem::class);
        $q = trim((string) $request->query('q', ''));
        abort_if(mb_strlen($q) < 3, 422, 'Type at least 3 characters.');
        $like = addcslashes($q, '%_\\').'%';
        $company = app(CurrentTenant::class)->companyId();
        $parameterId = $request->query('parameter_id');
        $paramCode = $parameterId === null ? null : DB::table('test_parameters')->where('id', $parameterId)->where('company_id', $company)->value('code');

        $orders = DB::table('orders as o')->join('patients as p', 'p.id', '=', 'o.patient_id')->where('o.company_id', $company)->where('o.status', '<>', 'cancelled')
            ->where(fn ($w) => $w->where('o.order_no', 'ilike', $like)->orWhereExists(fn ($e) => $e->selectRaw('1')->from('samples as s')->whereColumn('s.order_id', 'o.id')->where('s.barcode', 'ilike', $like)))
            ->whereIn('o.branch_id', app(CurrentTenant::class)->accessibleBranchIds())
            ->orderByDesc('o.ordered_at')->limit(8)->get(['o.id', 'o.order_no', 'o.ordered_at', 'p.name as patient', 'p.mrn']);
        $items = $orders->isEmpty() ? collect() : DB::table('order_items as oi')->forCompany()->join('tests as t', 't.id', '=', 'oi.test_id')->whereIn('oi.order_id', $orders->pluck('id'))->where('oi.item_type', 'test')->where('oi.status', '<>', 'cancelled')
            ->orderBy('t.sort_order')->get(['oi.id', 'oi.order_id', 't.name', 't.code', 'oi.test_id'])->groupBy('order_id');
        $withParam = $paramCode === null ? collect() : DB::table('test_parameters')->where('company_id', $company)->whereRaw('lower(code) = ?', [mb_strtolower($paramCode)])->whereNull('deleted_at')->pluck('test_id')->flip();

        return response()->json(['data' => $orders->map(fn ($o) => [
            'id' => $o->id, 'order_no' => $o->order_no, 'patient' => $o->patient, 'mrn' => $o->mrn, 'ordered_at' => $o->ordered_at,
            'items' => ($items[$o->id] ?? collect())->map(fn ($i) => ['id' => $i->id, 'name' => $i->name, 'code' => $i->code, 'has_parameter' => $withParam->has($i->test_id)])->values(),
        ])->values()]);
    }

    // ---- manual vs machine -------------------------------------------------------------------------------------------------------------------------

    public function resolveConflict(ConflictResolveRequest $request, string $conflict): JsonResponse|RedirectResponse
    {
        $row = ResultConflict::query()->findOrFail($conflict);
        $r = $this->conflicts->resolve($row, $request->validated('choice'), $request->user(), $request->validated('note'));

        return $this->done($request, $r->choice === 'machine' ? 'Analyzer value kept.' : 'Typed value kept.', ['id' => $r->id, 'choice' => $r->choice, 'result_id' => $r->result_id]);
    }
}
