<?php

namespace App\Http\Controllers\Lab;

use App\Http\Requests\Lab\AnalyzerAcceptRequest;
use App\Http\Requests\Lab\CsvImportRequest;
use App\Http\Requests\Lab\ReasonRequest;
use App\Models\Inventory\Instrument;
use App\Models\Result\AnalyzerMessage;
use App\Models\Result\AnalyzerReviewItem;
use App\Services\Analyzer\AnalyzerIngestionService;
use App\Services\Analyzer\AnalyzerParseException;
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
    public function __construct(private AnalyzerIngestionService $ingestion) {}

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
            ->selectRaw('(SELECT s.barcode FROM samples s WHERE s.id = analyzer_review_queue.sample_id) AS barcode')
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

        return $this->done($request, 'Value accepted.', ['result_id' => $r->id, 'status' => $r->status]);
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
            $r = $this->ingestion->ingest($instrument, (string) file_get_contents($request->file('file')->getRealPath()), 'file');
        } catch (AnalyzerParseException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['file' => [$e->getMessage()]]], 422);
        }

        return $this->done($request, 'CSV imported.', $r, 201);
    }
}
