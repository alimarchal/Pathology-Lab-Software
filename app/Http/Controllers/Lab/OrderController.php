<?php

namespace App\Http\Controllers\Lab;

use App\Http\Requests\Lab\OrderChangeRequest;
use App\Http\Requests\Lab\ReasonRequest;
use App\Http\Requests\Lab\StoreOrderRequest;
use App\Models\Billing\Invoice;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Services\Lab\OrderService;
use App\Services\Lab\ReceiptBuilder;
use App\Support\Lab\LabDay;
use App\Support\Perf\Pagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

class OrderController extends LabController
{
    public function __construct(private OrderService $orders, private ReceiptBuilder $receipts) {}

    public function index(Request $request): Response|JsonResponse
    {
        $this->allow('viewAny', Order::class);

        // Performance (docs/database.md): the invoice columns come from ONE lateral lookup per row of the page. The three correlated subselects this
        // replaces had no company_id, so they could not use invoices_order_idx (company_id, order_id) and scanned the whole invoices table per row.
        $invoice = DB::table('invoices as i')->select(['i.id', 'i.total', 'i.balance'])
            ->whereColumn('i.company_id', 'orders.company_id')->whereColumn('i.order_id', 'orders.id')->where('i.status', '<>', 'void')->limit(1);

        $list = QueryBuilder::for(Order::query()->join('patients', 'patients.id', '=', 'orders.patient_id')->leftJoinLateral($invoice, 'inv')
            ->select(['orders.id', 'orders.order_no', 'orders.patient_id', 'orders.referrer_id', 'orders.corporate_client_id', 'orders.collection_centre_id', 'orders.source', 'orders.status', 'orders.priority', 'orders.ordered_at', 'orders.branch_id', 'patients.name as patient_name', 'patients.mrn as patient_mrn',
                'inv.total as invoice_total', 'inv.balance as invoice_balance', 'inv.id as invoice_id']))
            ->allowedFilters(
                AllowedFilter::exact('status', 'orders.status'), AllowedFilter::exact('priority', 'orders.priority'), AllowedFilter::exact('source', 'orders.source'),
                AllowedFilter::exact('patient_id', 'orders.patient_id'), AllowedFilter::exact('referrer_id', 'orders.referrer_id'), AllowedFilter::exact('corporate_client_id', 'orders.corporate_client_id'),
                AllowedFilter::exact('collection_centre_id', 'orders.collection_centre_id'), AllowedFilter::exact('branch_id', 'orders.branch_id'), AllowedFilter::exact('created_by', 'orders.created_by'),
                AllowedFilter::partial('order_no', 'orders.order_no'), AllowedFilter::partial('patient_name', 'patients.name'), AllowedFilter::partial('mrn', 'patients.mrn'),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('orders.ordered_at', '>=', LabDay::start($v))),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('orders.ordered_at', '<', LabDay::after($v))),
                AllowedFilter::callback('department_id', fn ($q, $v) => $q->whereExists(fn ($e) => $e->select(DB::raw(1))->from('order_items as oi')->join('tests as t', 't.id', '=', 'oi.test_id')->whereColumn('oi.company_id', 'orders.company_id')->whereColumn('oi.order_id', 'orders.id')->where('t.department_id', $v))),
                AllowedFilter::callback('test_id', fn ($q, $v) => $q->whereExists(fn ($e) => $e->select(DB::raw(1))->from('order_items as oi')->whereColumn('oi.company_id', 'orders.company_id')->whereColumn('oi.order_id', 'orders.id')->where('oi.test_id', $v))),
                AllowedFilter::callback('unpaid', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereExists(fn ($e) => $e->select(DB::raw(1))->from('invoices as i')->whereColumn('i.company_id', 'orders.company_id')->whereColumn('i.order_id', 'orders.id')->where('i.status', '<>', 'void')->whereRaw('i.balance > 0')) : $q),
                AllowedFilter::callback('open', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereIn('orders.status', ['registered', 'sample_collected', 'in_progress']) : $q),
            )
            ->allowedSorts(AllowedSort::field('ordered_at', 'orders.ordered_at'), AllowedSort::field('order_no', 'orders.order_no'), AllowedSort::field('status', 'orders.status'), AllowedSort::field('priority', 'orders.priority'), AllowedSort::field('patient_name', 'patients.name'))
            ->defaultSort('-orders.ordered_at');

        // `?cursor=` (empty for the first page) = keyset pagination for API clients that walk the whole list: constant cost at any depth, no total.
        // Otherwise classic pages with a capped total (exact up to 10,000, then "10,000+"): counting 1M rows on every page view is what made this list slow.
        if (Pagination::wantsKeyset($request) && in_array($request->query('sort', '-ordered_at'), ['-ordered_at', '-orders.ordered_at'], true)) {
            return $this->page($request, 'Lab/Orders/Index', ['orders' => Pagination::keyset($list, $request, 'orders.ordered_at', 'orders.id', $this->perPage($request)), 'filters' => $request->query('filter', [])]);
        }

        $cap = [];
        $page = $list->paginate($this->perPage($request), ['*'], 'page', null, Pagination::cappedTotal($list, $cap))->withQueryString();

        return $this->page($request, 'Lab/Orders/Index', ['orders' => $page, 'orders_total_capped' => $cap['capped'] ?? false, 'filters' => $request->query('filter', [])]);
    }

    /** Price the basket without writing anything: totals, coupon effect, whether a discount would need approval. */
    public function quote(StoreOrderRequest $request): JsonResponse
    {
        $this->allow('create', Order::class);

        return response()->json(['data' => $this->orders->quote($request->validated(), $request->user())]);
    }

    public function store(StoreOrderRequest $request): JsonResponse|RedirectResponse
    {
        $this->allow('create', Order::class);
        $r = $this->orders->create($request->validated(), $request->user());

        return $this->done($request, 'Order created.', [
            'order' => $this->orderRow($r['order']), 'invoice' => $this->invoiceRow($r['invoice']),
            'samples' => collect($r['samples'])->map(fn ($s) => ['id' => $s->id, 'barcode' => $s->barcode, 'status' => $s->status, 'sample_type_id' => $s->sample_type_id, 'container_id' => $s->container_id])->values(),
            'pending_approvals' => collect($r['pending_approvals'])->map(fn ($a) => ['id' => $a->id, 'kind' => $a->kind, 'status' => $a->status])->values(),
            'warnings' => $r['warnings'], 'receipt' => $r['receipt'], 'insurance' => $r['insurance'] ?? null,
        ], 201);
    }

    public function show(Request $request, string $order): Response|JsonResponse
    {
        $model = Order::query()->with(['patient:id,mrn,name,sex,dob', 'referrer:id,name', 'corporateClient:id,name', 'collectionCentre:id,name', 'homeCollectionVisits'])->findOrFail($order);
        $this->allow('view', $model);

        $items = OrderItem::query()->join('tests', 'tests.id', '=', 'order_items.test_id')->where('order_items.order_id', $model->id)
            ->orderBy('order_items.created_at')->orderBy('order_items.id')->get(['order_items.id', 'order_items.parent_item_id', 'order_items.item_type', 'order_items.test_id', 'order_items.package_id', 'order_items.list_price', 'order_items.discount_amount', 'order_items.net_price', 'order_items.status', 'order_items.tat_due_at', 'tests.name as test_name', 'tests.code as test_code']);
        $invoice = Invoice::query()->where('order_id', $model->id)->with(['payments', 'discounts'])->first();

        return $this->page($request, 'Lab/Orders/Show', [
            'order' => $this->orderRow($model) + ['patient' => $model->patient?->only(['id', 'mrn', 'name', 'sex', 'dob']), 'referrer' => $model->referrer?->only(['id', 'name']), 'corporate' => $model->corporateClient?->only(['id', 'name']), 'centre' => $model->collectionCentre?->only(['id', 'name']), 'home_visit' => $model->homeCollectionVisits->first()],
            'items' => $items,
            'samples' => DB::table('samples')->where('company_id', $model->company_id)->where('order_id', $model->id)->orderBy('created_at')->get(['id', 'barcode', 'status', 'sample_type_id', 'container_id', 'collected_at', 'received_at']),
            'invoice' => $invoice === null ? null : $this->invoiceRow($invoice) + ['payments' => $invoice->payments->map->only(['id', 'receipt_no', 'method', 'amount', 'status', 'received_at'])->values(), 'discounts' => $invoice->discounts->map->only(['id', 'amount', 'mode', 'reason', 'source', 'type_key', 'type_name'])->values()],
        ]);
    }

    public function update(OrderChangeRequest $request, string $order): JsonResponse|RedirectResponse
    {
        $model = Order::query()->findOrFail($order);
        $this->allow('update', $model);
        $d = $request->validated();
        $items = $d['items'] ?? null;
        unset($d['items']);

        $result = $d === [] ? $model : $this->orders->update($model, $d, $request->user());
        if ($items !== null) {
            $this->orders->addItems($result, $items, $request->user());
        }

        return $this->done($request, 'Order updated.', $this->orderRow($result->refresh()));
    }

    public function cancelItem(ReasonRequest $request, string $order, string $item): JsonResponse|RedirectResponse
    {
        $model = Order::query()->findOrFail($order);
        $this->allow('cancel', $model);
        $line = OrderItem::query()->where('order_id', $model->id)->findOrFail($item);

        return $this->done($request, 'Test removed from the order.', $this->orderRow($this->orders->cancelItem($model, $line, $request->validated('reason'), $request->user())));
    }

    public function cancel(ReasonRequest $request, string $order): JsonResponse|RedirectResponse
    {
        $model = Order::query()->findOrFail($order);
        $this->allow('cancel', $model);

        return $this->done($request, 'Order cancelled.', $this->orderRow($this->orders->cancel($model, $request->validated('reason'), $request->user())));
    }

    public function receipt(Request $request, string $order): JsonResponse
    {
        $model = Order::query()->findOrFail($order);
        $this->allow('print', $model);
        $invoice = Invoice::query()->where('order_id', $model->id)->firstOrFail();

        return response()->json(['data' => $this->receipts->forInvoice($invoice)]);
    }

    /** @return array<string, mixed> */
    private function orderRow(Order $o): array
    {
        return ['id' => $o->id, 'order_no' => $o->order_no, 'patient_id' => $o->patient_id, 'status' => $o->status, 'priority' => $o->priority, 'source' => $o->source, 'ordered_at' => $o->ordered_at?->toIso8601String(), 'clinical_notes' => $o->clinical_notes, 'referrer_id' => $o->referrer_id, 'corporate_client_id' => $o->corporate_client_id, 'collection_centre_id' => $o->collection_centre_id, 'cancelled_at' => $o->cancelled_at?->toIso8601String(), 'cancel_reason' => $o->cancel_reason];
    }

    /** @return array<string, mixed> */
    private function invoiceRow(Invoice $i): array
    {
        return ['id' => $i->id, 'invoice_no' => $i->invoice_no, 'status' => $i->status, 'subtotal' => $i->subtotal, 'discount_total' => $i->discount_total, 'tax_total' => $i->tax_total, 'total' => $i->total, 'amount_paid' => $i->amount_paid, 'balance' => $i->balance, 'due_date' => $i->due_date?->toDateString()];
    }
}
