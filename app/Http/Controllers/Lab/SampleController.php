<?php

namespace App\Http\Controllers\Lab;

use App\Exceptions\LabRuleViolation;
use App\Http\Requests\Lab\SampleRejectRequest;
use App\Models\Lab\RejectionReason;
use App\Models\Order\OrderItem;
use App\Models\Order\Sample;
use App\Models\Result\Result;
use App\Services\Lab\SampleNumberer;
use App\Services\Lab\SampleService;
use App\Support\Lab\LabSettings;
use App\Support\Perf\Pagination;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

/** Tube tracking (collect / receive / reject) and the per-department worklists of order lines. */
class SampleController extends LabController
{
    public function __construct(private SampleService $samples, private CurrentTenant $tenant, private SampleNumberer $numbering) {}

    public function index(Request $request): Response|JsonResponse
    {
        $this->allow('viewAny', Sample::class);

        $list = QueryBuilder::for(Sample::query()->join('orders', 'orders.id', '=', 'samples.order_id')->join('patients', 'patients.id', '=', 'orders.patient_id')->join('sample_types', 'sample_types.id', '=', 'samples.sample_type_id')
            ->select(['samples.id', 'samples.barcode', 'samples.status', 'samples.order_id', 'samples.branch_id', 'samples.sample_type_id', 'samples.container_id', 'samples.collected_at', 'samples.received_at', 'samples.rejected_at', 'samples.rejection_reason_id', 'samples.created_at', 'orders.order_no', 'orders.priority', 'patients.name as patient_name', 'patients.mrn as patient_mrn', 'sample_types.name as sample_type']))
            ->allowedFilters(
                AllowedFilter::exact('status', 'samples.status'), AllowedFilter::exact('sample_type_id', 'samples.sample_type_id'), AllowedFilter::exact('container_id', 'samples.container_id'), AllowedFilter::exact('branch_id', 'samples.branch_id'),
                AllowedFilter::exact('order_id', 'samples.order_id'), AllowedFilter::exact('priority', 'orders.priority'), AllowedFilter::exact('barcode', 'samples.barcode'),
                AllowedFilter::partial('order_no', 'orders.order_no'), AllowedFilter::partial('patient_name', 'patients.name'), AllowedFilter::partial('mrn', 'patients.mrn'),
                AllowedFilter::callback('department_id', fn ($q, $v) => $q->whereExists(fn ($e) => $e->select(DB::raw(1))->from('sample_order_items as soi')->join('order_items as oi', 'oi.id', '=', 'soi.order_item_id')->join('tests as t', 't.id', '=', 'oi.test_id')->whereColumn('soi.sample_id', 'samples.id')->where('t.department_id', $v))),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('samples.created_at', '>=', $v)),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('samples.created_at', '<', Carbon::parse($v)->addDay()->startOfDay())),
                AllowedFilter::callback('waiting_receive', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('samples.status', 'collected') : $q),
                AllowedFilter::callback('waiting_collect', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('samples.status', 'pending') : $q),
            )
            ->allowedSorts(AllowedSort::field('created_at', 'samples.created_at'), AllowedSort::field('barcode', 'samples.barcode'), AllowedSort::field('status', 'samples.status'), AllowedSort::field('collected_at', 'samples.collected_at'), AllowedSort::field('order_no', 'orders.order_no'))
            ->defaultSort('-samples.created_at')
            ->paginate($this->perPage($request))->withQueryString();

        return $this->page($request, 'Lab/Samples/Index', ['samples' => $list, 'filters' => $request->query('filter', []), 'numbering_mode' => $this->numbering->mode((string) $this->tenant->companyId(), $this->tenant->branchId()), 'rejection_reasons' => RejectionReason::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'requires_recollection'])]);
    }

    /** Scan a barcode: the tube, its order and the tests on it. */
    public function lookup(Request $request, string $barcode): JsonResponse
    {
        $this->allow('viewAny', Sample::class);
        $sample = Sample::query()->where('barcode', $barcode)->firstOrFail();
        $tests = DB::table('sample_order_items as soi')->forCompany()->join('order_items as oi', 'oi.id', '=', 'soi.order_item_id')->join('tests as t', 't.id', '=', 'oi.test_id')->where('soi.sample_id', $sample->id)->get(['oi.id as order_item_id', 't.name', 't.code', 'oi.status']);
        $order = DB::table('orders as o')->forCompany()->join('patients as p', 'p.id', '=', 'o.patient_id')->where('o.id', $sample->order_id)->first(['o.id', 'o.order_no', 'o.priority', 'p.name as patient_name', 'p.mrn', 'p.sex']);

        return response()->json(['data' => ['sample' => $sample->only(['id', 'barcode', 'status', 'order_id', 'collected_at', 'received_at']), 'order' => $order, 'tests' => $tests]]);
    }

    /** Same as lookup() but the barcode travels in the query: a number may contain "/", which cannot sit in a URL path. */
    public function scan(Request $request): JsonResponse
    {
        return $this->lookup($request, strtoupper((string) $request->validate(['barcode' => ['required', 'string', 'max:40']])['barcode']));
    }

    /** `barcode` (optional): the tube number scanned or typed at the desk; required while a manual-numbering tube has none, refused when the lab numbers automatically. */
    public function collect(Request $request, string $sample): JsonResponse|RedirectResponse
    {
        $model = Sample::query()->findOrFail($sample);
        $this->allow('collect', $model);
        $barcode = $request->validate(['barcode' => ['nullable', 'string', 'max:40']])['barcode'] ?? null;
        $done = $this->samples->collect($model, $request->user(), $barcode);

        return $this->done($request, 'Sample collected.', $done->only(['id', 'barcode', 'status', 'collected_at']) + ['label_url' => route('print.labels', ['sample_ids' => [$done->id]])]);
    }

    /** Renumber an existing tube (samples.edit_barcode): audited, returns the label to reprint. */
    public function changeBarcode(Request $request, string $sample): JsonResponse|RedirectResponse
    {
        $model = Sample::query()->findOrFail($sample);
        $this->allow('editBarcode', $model);
        $d = $request->validate(['barcode' => ['required', 'string', 'max:40']]);
        $done = $this->samples->changeBarcode($model, $d['barcode'], $request->user());

        return $this->done($request, 'Tube barcode changed.', $done->only(['id', 'barcode', 'status']) + ['label_url' => route('print.labels', ['sample_ids' => [$done->id]])]);
    }

    public function receive(Request $request, string $sample): JsonResponse|RedirectResponse
    {
        $model = Sample::query()->findOrFail($sample);
        $this->allow('receive', $model);

        return $this->done($request, 'Sample received.', $this->samples->receive($model, $request->user())->only(['id', 'barcode', 'status', 'received_at']));
    }

    /** Receive many tubes at once (bench scan): returns what worked and what did not, one bad tube does not stop the rest. */
    public function bulkReceive(Request $request): JsonResponse
    {
        $this->allow('receive', Sample::class);
        $barcodes = $request->validate(['barcodes' => ['required', 'array', 'min:1', 'max:200'], 'barcodes.*' => ['string', 'max:40']])['barcodes'];
        $found = Sample::query()->whereIn('barcode', $barcodes)->get()->keyBy('barcode');
        $ok = [];
        $failed = [];

        foreach ($barcodes as $code) {
            try {
                $s = $found[$code] ?? null;
                if ($s === null) {
                    $failed[] = ['barcode' => $code, 'reason' => 'not_found'];

                    continue;
                }
                $this->samples->receive($s, $request->user());
                $ok[] = $code;
            } catch (LabRuleViolation $e) {
                $failed[] = ['barcode' => $code, 'reason' => $e->reason];
            }
        }

        return response()->json(['data' => ['received' => $ok, 'failed' => $failed]]);
    }

    public function reject(SampleRejectRequest $request, string $sample): JsonResponse|RedirectResponse
    {
        $model = Sample::query()->findOrFail($sample);
        $this->allow('reject', $model);
        $reason = RejectionReason::query()->findOrFail($request->validated('rejection_reason_id'));
        $r = $this->samples->reject($model, $reason, $request->validated('note'), $request->user());

        return $this->done($request, 'Sample rejected.', ['sample' => $r['sample']->only(['id', 'barcode', 'status']), 'replacement' => $r['replacement']?->only(['id', 'barcode', 'status'])]);
    }

    /** Order lines waiting in a department (or all), the technician's and pathologist's work queue. */
    public function worklist(Request $request): Response|JsonResponse
    {
        $this->allow('viewAny', Result::class);
        $branches = $this->tenant->branchId() !== null ? [$this->tenant->branchId()] : $this->tenant->accessibleBranchIds($request->user());

        // Lines that reached this branch on a live transfer are the only reason to look beyond the branch's own orders. Almost always there are none, and then a plain
        // branch predicate lets the planner start from the worklist index and probe orders by key; the OR ... EXISTS form forces a join over every order.
        $inbound = DB::table('sample_transfers')->where('company_id', $this->tenant->companyId())->whereIn('to_branch_id', $branches)->whereIn('status', ['in_transit', 'received'])->exists();

        $base = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')->join('patients', 'patients.id', '=', 'orders.patient_id')
            ->join('tests', 'tests.id', '=', 'order_items.test_id')->join('departments', 'departments.id', '=', 'tests.department_id')
            ->leftJoin('narrative_templates', 'narrative_templates.id', '=', 'tests.narrative_template_id')
            ->where(fn ($b) => $inbound ? $b->whereIn('orders.branch_id', $branches)->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('sample_order_items as soi')->join('sample_transfers as st', fn ($j) => $j->on('st.sample_id', '=', 'soi.sample_id')->on('st.company_id', '=', 'soi.company_id'))->whereColumn('soi.order_item_id', 'order_items.id')->whereIn('st.to_branch_id', $branches)->whereIn('st.status', ['in_transit', 'received'])) : $b->whereIn('orders.branch_id', $branches))->whereNotIn('order_items.status', ['cancelled'])->where('orders.status', '<>', 'cancelled')
            ->where('order_items.item_type', 'test')
            ->select(['order_items.id', 'order_items.order_id', 'order_items.status', 'order_items.tat_due_at', 'orders.order_no', 'orders.priority', 'orders.ordered_at', 'patients.name as patient_name', 'patients.mrn as patient_mrn', 'patients.sex', 'tests.id as test_id', 'tests.name as test_name', 'tests.code as test_code', 'tests.kind', 'departments.id as department_id', 'departments.name as department', 'narrative_templates.modality', 'narrative_templates.name as template_name'])
            // referral: the branch that owns the order, and whether this line reached us on a live transfer from another branch
            ->selectRaw('(SELECT b.name FROM branches b WHERE b.id = orders.branch_id) AS ordering_branch')
            ->selectRaw('(orders.branch_id NOT IN (SELECT unnest(?::uuid[]))) AS referred_in', ['{'.implode(',', $branches).'}'])
            ->selectRaw('(order_items.tat_due_at IS NOT NULL AND order_items.tat_due_at < now() AND order_items.status NOT IN (\'approved\', \'cancelled\')) AS tat_overdue')
            // queue triage for the approval screen: how many values on the line are abnormal / critical (lab results and narrative findings)
            ->selectRaw('(SELECT count(*) FROM results r WHERE r.order_item_id = order_items.id AND r.flag IS NOT NULL AND r.flag <> \'normal\') AS abnormal_count')
            ->selectRaw('((SELECT count(*) FROM results r WHERE r.order_item_id = order_items.id AND r.flag IN (\'critical_low\', \'critical_high\')) + (SELECT count(*) FROM narrative_results nr WHERE nr.order_item_id = order_items.id AND nr.is_critical)) AS critical_count');

        $list = QueryBuilder::for($base)
            ->allowedFilters(
                AllowedFilter::exact('department_id', 'tests.department_id'), AllowedFilter::exact('status', 'order_items.status'), AllowedFilter::exact('priority', 'orders.priority'), AllowedFilter::exact('test_id', 'order_items.test_id'),
                AllowedFilter::exact('kind', 'tests.kind'), AllowedFilter::exact('modality', 'narrative_templates.modality'), AllowedFilter::exact('order_id', 'order_items.order_id'), AllowedFilter::partial('order_no', 'orders.order_no'), AllowedFilter::partial('patient_name', 'patients.name'), AllowedFilter::partial('mrn', 'patients.mrn'),
                AllowedFilter::callback('overdue', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereNotNull('order_items.tat_due_at')->where('order_items.tat_due_at', '<', now())->whereNotIn('order_items.status', ['approved']) : $q),
                AllowedFilter::callback('stage', fn ($q, $v) => match ($v) {
                    'to_collect' => $q->where('order_items.status', 'pending'), 'to_enter' => $q->whereIn('order_items.status', LabSettings::get('results.require_sample_collected', false) ? ['sample_collected', 'in_progress'] : ['pending', 'sample_collected', 'in_progress']),
                    'to_verify' => $q->where('order_items.status', 'resulted'), 'to_approve' => $q->where('order_items.status', 'verified'), 'done' => $q->where('order_items.status', 'approved'), default => $q,
                }),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('orders.ordered_at', '>=', $v)),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('orders.ordered_at', '<', Carbon::parse($v)->addDay()->startOfDay())),
            )
            ->allowedSorts(AllowedSort::field('tat_due_at', 'order_items.tat_due_at'), AllowedSort::field('ordered_at', 'orders.ordered_at'), AllowedSort::field('priority', 'orders.priority'), AllowedSort::field('status', 'order_items.status'), AllowedSort::field('patient_name', 'patients.name'), AllowedSort::field('order_no', 'orders.order_no'))
            ->defaultSort('order_items.tat_due_at')
            // tenant predicate on the big table itself so the (company_id, status, ...) worklist index is usable
            ->where('order_items.company_id', $this->tenant->companyId());

        // A worklist is the OPEN work. Without any narrowing filter, leave out finished lines (`filter[stage]=done` still shows them): at a million orders
        // the approved lines are the vast majority and nobody works from them.
        $narrowing = array_intersect(array_keys((array) $request->query('filter', [])), ['stage', 'status', 'order_id', 'order_no', 'patient_name', 'mrn', 'from', 'to', 'test_id']);
        if ($narrowing === []) {
            // spelled as an IN list (not <> 'approved') so the planner can prove the partial order_items_worklist_idx predicate
            $list->whereIn('order_items.status', ['pending', 'sample_collected', 'in_progress', 'resulted', 'verified']);
        }

        // total capped at 1,000 ("1,000+"): a worklist is read from the top, and a small cap lets the planner walk the (status, tat) index instead of joining everything
        $cap = [];
        $list = $list->paginate($this->perPage($request, 50), ['*'], 'page', null, Pagination::cappedTotal($list, $cap, 1_000))->withQueryString();

        return $this->page($request, 'Lab/Worklist', ['items' => $list, 'items_total_capped' => $cap['capped'] ?? false, 'filters' => $request->query('filter', []), 'departments' => DB::table('departments')->where('company_id', $this->tenant->companyId())->orderBy('name')->get(['id', 'name'])]);
    }
}
