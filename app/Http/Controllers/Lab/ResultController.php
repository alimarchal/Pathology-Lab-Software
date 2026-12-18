<?php

namespace App\Http\Controllers\Lab;

use App\Http\Requests\Lab\CriticalCallRequest;
use App\Http\Requests\Lab\NotPerformedRequest;
use App\Http\Requests\Lab\ResultAmendRequest;
use App\Http\Requests\Lab\ResultEntryRequest;
use App\Http\Requests\Lab\VerifyApproveRequest;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Result\Result;
use App\Models\Result\ResultAmendment;
use App\Services\Analyzer\AnalyzerSheetDecorator;
use App\Services\Results\ResultEntryService;
use App\Services\Results\ResultSheetService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

/** The result sheet of one order and every action on its values. Permissions per department are enforced inside the services. */
class ResultController extends LabController
{
    public function __construct(private ResultSheetService $sheet, private ResultEntryService $entry) {}

    public function show(Request $request, string $order): Response|JsonResponse
    {
        $this->allow('viewAny', Result::class);
        $model = Order::query()->findOrFail($order);

        return $this->page($request, 'Lab/Results/Sheet', ['sheet' => app(AnalyzerSheetDecorator::class)->decorate($this->sheet->load($model, $request->user()), $request->user())]);
    }

    /** Prefill `allow_default` parameters as drafts (never as entered values). */
    public function prefill(Request $request, string $order): JsonResponse
    {
        $this->allow('enter', Result::class);

        return response()->json(['data' => ['prefilled' => $this->sheet->prefillDefaults(Order::query()->findOrFail($order), $request->user())]]);
    }

    /** Live flags / calculated values while typing; nothing is stored. */
    public function evaluate(Request $request, string $order): JsonResponse
    {
        $this->allow('viewAny', Result::class);
        $d = $request->validate(['inputs' => ['required', 'array', 'max:100'], 'inputs.*' => ['array', 'max:300'], 'inputs.*.*' => ['nullable', 'string', 'max:2000']]);

        return response()->json(['data' => $this->sheet->evaluate(Order::query()->findOrFail($order), $d['inputs'])]);
    }

    public function save(ResultEntryRequest $request, string $order): JsonResponse|RedirectResponse
    {
        $this->allow('enter', Result::class);

        return $this->done($request, 'Results saved.', $this->entry->save(Order::query()->findOrFail($order), $request->user(), $request->validated('entries'), $request->validated('mode') ?? 'enter'));
    }

    public function confirmSection(Request $request, string $order, string $item): JsonResponse|RedirectResponse
    {
        $this->allow('enter', Result::class);

        return $this->done($request, 'Section confirmed.', ['confirmed' => $this->entry->confirmSection(Order::query()->findOrFail($order), $item, $request->user())]);
    }

    public function allNormal(Request $request, string $order, string $item): JsonResponse|RedirectResponse
    {
        $this->allow('enter', Result::class);

        return $this->done($request, 'Marked all normal.', ['entered' => $this->entry->allNormal(Order::query()->findOrFail($order), $item, $request->user())]);
    }

    public function notPerformed(NotPerformedRequest $request, string $order, string $item, string $parameter): JsonResponse|RedirectResponse
    {
        $this->allow('enter', Result::class);

        return $this->done($request, 'Saved.', $this->entry->setNotPerformed(Order::query()->findOrFail($order), $item, $parameter, $request->boolean('not_performed'), $request->validated('reason'), $request->user()));
    }

    public function verify(VerifyApproveRequest $request, string $order): JsonResponse|RedirectResponse
    {
        $this->allow('verify', Result::class);

        return $this->done($request, 'Verified.', $this->entry->verify(Order::query()->findOrFail($order), $request->user(), $request->validated()));
    }

    public function approve(VerifyApproveRequest $request, string $order): JsonResponse|RedirectResponse
    {
        $this->allow('approve', Result::class);

        return $this->done($request, 'Approved.', $this->entry->approve(Order::query()->findOrFail($order), $request->user(), $request->validated()));
    }

    public function criticalCall(CriticalCallRequest $request, string $result): JsonResponse|RedirectResponse
    {
        $this->allow('notifyCritical', Result::class);
        $d = $request->validated();
        $r = $this->entry->logCriticalCall($this->resultFor($result), $request->user(), $d['called_to'], $d['role'], true, $d['contact'] ?? null, $d['notes'] ?? null);

        return $this->done($request, 'Critical call logged.', $r->only(['id', 'critical_notified_at']), 201);
    }

    public function amend(ResultAmendRequest $request, string $result): JsonResponse|RedirectResponse
    {
        $this->allow('amend', Result::class);
        $d = $request->validated();
        $call = isset($d['critical_call']) ? ['called_to_name' => $d['critical_call']['called_to'], 'called_to_role' => $d['critical_call']['role'], 'read_back_confirmed' => (bool) $d['critical_call']['read_back'], 'contact' => $d['critical_call']['contact'] ?? null, 'notes' => $d['critical_call']['notes'] ?? null] : null;
        $a = $this->entry->amend($this->resultFor($result), $request->user(), $d['value'], $d['reason'], $call);

        return $this->done($request, 'Result amended.', $a->only(['id', 'result_id', 'old_value_text', 'new_value_text', 'reason', 'amended_at', 'approved_by']), 201);
    }

    public function approveAmendment(Request $request, string $amendment): JsonResponse|RedirectResponse
    {
        $this->allow('approve', Result::class);
        $a = $this->entry->approveAmendment(ResultAmendment::query()->findOrFail($amendment), $request->user());

        return $this->done($request, 'Amendment approved.', $a->only(['id', 'approved_by', 'approved_at']));
    }

    /** Amendment trail of a result (who changed what, why, who signed). */
    public function amendments(Request $request, string $result): JsonResponse
    {
        $this->allow('view', Result::class);

        return response()->json(['data' => ResultAmendment::query()->where('result_id', $this->resultFor($result)->id)->orderBy('amended_at')->get()]);
    }

    /** Results index (history / audit): maximal filters. */
    public function index(Request $request): Response|JsonResponse
    {
        $this->allow('viewAny', Result::class);
        $branches = app(CurrentTenant::class)->branchId() !== null ? [app(CurrentTenant::class)->branchId()] : app(CurrentTenant::class)->accessibleBranchIds($request->user());

        $q = Result::query()->join('order_items', 'order_items.id', '=', 'results.order_item_id')->join('orders', 'orders.id', '=', 'order_items.order_id')->join('test_parameters', 'test_parameters.id', '=', 'results.parameter_id')
            ->whereIn('orders.branch_id', $branches)
            ->select(['results.id', 'results.order_item_id', 'order_items.order_id', 'orders.order_no', 'orders.patient_id', 'results.parameter_id', 'test_parameters.name as parameter', 'results.value_text', 'results.unit_snapshot', 'results.flag', 'results.status', 'results.source', 'results.is_critical', 'results.delta_flag', 'results.auto_verified', 'results.entered_at', 'results.verified_at', 'results.approved_at']);

        $list = QueryBuilder::for($q)
            ->allowedFilters(
                AllowedFilter::exact('status', 'results.status'), AllowedFilter::exact('flag', 'results.flag'), AllowedFilter::exact('source', 'results.source'), AllowedFilter::exact('is_critical', 'results.is_critical'),
                AllowedFilter::exact('delta_flag', 'results.delta_flag'), AllowedFilter::exact('auto_verified', 'results.auto_verified'), AllowedFilter::exact('order_id', 'order_items.order_id'), AllowedFilter::exact('patient_id', 'orders.patient_id'),
                AllowedFilter::exact('parameter_id', 'results.parameter_id'), AllowedFilter::exact('instrument_id', 'results.instrument_id'), AllowedFilter::exact('entered_by', 'results.entered_by'), AllowedFilter::exact('approved_by', 'results.approved_by'),
                AllowedFilter::partial('order_no', 'orders.order_no'),
                AllowedFilter::callback('pending_critical_call', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('results.is_critical', true)->whereNull('results.critical_notified_at') : $q),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('results.entered_at', '>=', $v)),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('results.entered_at', '<', Carbon::parse($v)->addDay()->startOfDay())),
            )
            ->allowedSorts(AllowedSort::field('entered_at', 'results.entered_at'), AllowedSort::field('approved_at', 'results.approved_at'), AllowedSort::field('status', 'results.status'), AllowedSort::field('flag', 'results.flag'))
            ->defaultSort('-results.entered_at')
            ->paginate($this->perPage($request, 50))->withQueryString();

        return $this->page($request, 'Lab/Results/Index', ['results' => $list, 'filters' => $request->query('filter', [])]);
    }

    private function resultFor(string $id): Result
    {
        $r = Result::query()->findOrFail($id);
        $orderId = OrderItem::query()->whereKey($r->order_item_id)->value('order_id');
        Order::query()->findOrFail($orderId); // branch scope: a result of an order you cannot see is a 404

        return $r;
    }
}
