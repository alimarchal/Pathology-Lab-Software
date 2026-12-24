<?php

namespace App\Http\Controllers\Ai;

use App\Http\Controllers\Lab\LabController;
use App\Http\Requests\Ai\ApprovePatientSummaryRequest;
use App\Http\Requests\Ai\PatientSummaryRequest;
use App\Http\Requests\Ai\PrintAiAnalysisRequest;
use App\Http\Requests\Ai\RequestAiAnalysisRequest;
use App\Http\Requests\Ai\ReviewAiAnalysisRequest;
use App\Models\Ai\AiAnalysis;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Services\Ai\AiAnalysisPresenter;
use App\Services\Ai\AiAnalysisService;
use App\Services\Ai\AiSettings;
use App\Services\AuditLogger;
use App\Services\Reports\ReportEngine;
use App\Support\Ai\AiWarning;
use App\Support\Lab\LabDay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** AI-assisted analysis: request, list, show, doctor review, print toggle, patient summary. Every JSON answer carries the fixed `ai_warning`. */
class AiAnalysisController extends LabController
{
    public function __construct(private AiAnalysisService $service, private AiAnalysisPresenter $presenter, private AiSettings $settings) {}

    public function index(Request $request): Response|JsonResponse
    {
        abort_unless($this->settings->isActive(), 404);   // a feature that is off has no screen, no list and no API
        $this->allow('viewAny', AiAnalysis::class);

        $list = QueryBuilder::for(AiAnalysis::query()->with('order:id,order_no,status'))
            ->allowedFilters(
                AllowedFilter::exact('status'), AllowedFilter::exact('review_decision'), AllowedFilter::exact('order_id'), AllowedFilter::exact('source'),
                AllowedFilter::exact('confidence_label'), AllowedFilter::callback('models_disagree', fn ($q, $v) => $q->where('models_disagree', filter_var($v, FILTER_VALIDATE_BOOLEAN))),
                AllowedFilter::callback('pending_review', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('status', 'done')->whereNull('review_decision') : $q),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('created_at', '>=', LabDay::start($v))),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('created_at', '<', LabDay::after($v))),
            )
            ->allowedSorts('created_at', 'confidence_score', 'urgency')->defaultSort('-created_at')
            ->paginate($this->perPage($request))->withQueryString();

        $list->setCollection($list->getCollection()->map(fn (AiAnalysis $a) => $this->presenter->toArray($a, false) + ['order_no' => $a->order?->order_no]));

        return $this->page($request, 'Lab/Ai/Index', ['analyses' => $list, 'filters' => $request->query('filter', []), 'ai_warning' => AiWarning::payload()]);
    }

    public function forOrder(Request $request, string $order): Response|JsonResponse
    {
        abort_unless($this->settings->isActive(), 404);
        $this->allow('viewAny', AiAnalysis::class);
        $o = Order::query()->findOrFail($order);

        $rows = AiAnalysis::query()->where('order_id', $o->getKey())->with(['findings', 'reviewedBy:id,name', 'runs'])->latest('created_at')->limit(20)->get()
            ->map(fn (AiAnalysis $a) => $this->presenter->toArray($a));

        return $this->page($request, 'Lab/Ai/Order', [
            // more than one test: the doctor may analyse one of them, so each test's own report carries its own analysis
            'tests' => OrderItem::query()->where('order_id', $o->getKey())->where('item_type', 'test')->where('status', '<>', 'cancelled')->with('test:id,name,company_id')->orderBy('created_at')->get()
                ->map(fn (OrderItem $i) => ['id' => $i->getKey(), 'name' => $i->test?->name])->filter(fn (array $x) => $x['name'] !== null)->values(),
            'order_id' => $o->getKey(), 'analyses' => $rows, 'ai_warning' => AiWarning::payload(),
            'can' => ['request' => $request->user()->can('ai.request'), 'review' => $request->user()->can('ai.review')],
            'ai' => ['active' => $this->settings->isActive(), 'languages' => $this->settings->languages(), 'print_language' => app(ReportEngine::class)->aiLanguage((string) $o->company_id), 'ready' => $this->settings->isActive() && $this->hasModels(), 'state' => $this->state()],
        ]);
    }

    public function store(RequestAiAnalysisRequest $request, string $order): JsonResponse|RedirectResponse
    {
        $this->allow('request', AiAnalysis::class);
        $o = Order::query()->findOrFail($order);
        $item = $request->validated('order_item_id') ? OrderItem::query()->where('order_id', $o->getKey())->findOrFail($request->validated('order_item_id')) : null;

        ['analysis' => $a, 'created' => $created] = $this->service->request($o, $request->user(), $item);

        return $this->done($request, $created ? 'AI analysis queued.' : 'This input was already analysed.', $this->data($a->fresh(['findings', 'reviewedBy', 'runs'])) + ['created' => $created], $created ? 202 : 200);
    }

    public function show(Request $request, string $analysis): Response|JsonResponse
    {
        $this->allow('view', AiAnalysis::class);
        $a = $this->load($analysis);
        app(AuditLogger::class)->viewed($a, ['via' => 'ai-analysis']);

        return $this->page($request, 'Lab/Ai/Show', ['analysis' => $this->presenter->toArray($a), 'ai_warning' => AiWarning::payload(), 'can' => ['review' => $request->user()->can('ai.review'), 'request' => $request->user()->can('ai.request')], 'ai' => ['languages' => $this->settings->languages()]]);
    }

    public function review(ReviewAiAnalysisRequest $request, string $analysis): JsonResponse|RedirectResponse
    {
        $this->allow('review', AiAnalysis::class);
        $d = $request->validated();
        $a = $this->service->review($this->load($analysis), $request->user(), $d['decision'], $d['edited_text'] ?? null, $d['edited_text_ur'] ?? null, $d['note'] ?? null);

        return $this->done($request, 'Decision saved.', $this->data($a->load(['findings', 'reviewedBy', 'runs'])));
    }

    public function printToggle(PrintAiAnalysisRequest $request, string $analysis): JsonResponse|RedirectResponse
    {
        $this->allow('review', AiAnalysis::class);
        $a = $this->service->setPrint($this->load($analysis), $request->user(), $request->boolean('print'), $request->validated('language'));

        return $this->done($request, $a->printed_on_report ? 'The AI section prints on the report.' : 'The AI section will not print.', $this->data($a->load(['findings', 'reviewedBy', 'runs'])));
    }

    public function patientSummary(PatientSummaryRequest $request, string $analysis): JsonResponse|RedirectResponse
    {
        $this->allow('review', AiAnalysis::class);
        $a = $this->service->generatePatientSummary($this->load($analysis), $request->user(), $request->validated('language'));

        return $this->done($request, 'Patient summary written. A doctor must approve it before the patient sees it.', $this->data($a->load(['findings', 'reviewedBy', 'runs'])), 201);
    }

    public function approvePatientSummary(ApprovePatientSummaryRequest $request, string $analysis): JsonResponse|RedirectResponse
    {
        $this->allow('review', AiAnalysis::class);
        $a = $this->service->approvePatientSummary($this->load($analysis), $request->user(), $request->validated('text'));

        return $this->done($request, 'Patient summary approved.', $this->data($a->load(['findings', 'reviewedBy', 'runs'])));
    }

    /** Why the panel may be inactive: platform_off | off | consent_missing | no_models | ready (the screen tells the user honestly). */
    private function state(): string
    {
        if (! config('ai.enabled')) {
            return 'platform_off';
        }

        $raw = $this->settings->raw();

        return match (true) {
            $raw['enabled'] !== true => 'off',
            ! $this->settings->consentIsCurrent($raw) => 'consent_missing',
            ! $this->hasModels() => 'no_models',
            default => 'ready',
        };
    }

    /** True when at least one model has a usable key (the panel says "AI unavailable" honestly otherwise). */
    private function hasModels(): bool
    {
        try {
            return $this->settings->resolveProviders() !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    private function load(string $id): AiAnalysis
    {
        return AiAnalysis::query()->with(['findings', 'reviewedBy:id,name', 'runs'])->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function data(AiAnalysis $a): array
    {
        return ['analysis' => $this->presenter->toArray($a)];
    }

    protected function done(Request $request, string $message, array $data = [], int $status = 200): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json(['message' => $message, 'data' => $data, 'ai_warning' => AiWarning::payload()], $status) : back()->with('success', $message);
    }
}
