<?php

namespace App\Http\Controllers\Admin;

use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseOrderLine;
use App\Services\Admin\StockService;
use App\Services\NumberSequenceService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** Purchase orders: draft -> sent -> (partially) received, with goods receipt creating dated batches and ledger rows. */
class PurchaseOrderController extends AdminController
{
    public function __construct(private readonly StockService $stock, private readonly NumberSequenceService $numbers) {}

    private function scoped()
    {
        return PurchaseOrder::allBranches()->whereIn('purchase_orders.branch_id', app(CurrentTenant::class)->accessibleBranchIds());
    }

    public function index(Request $request): JsonResponse
    {
        $total = '(select coalesce(sum(l.qty_ordered * l.unit_cost),0) from purchase_order_lines l where l.purchase_order_id = purchase_orders.id)';
        $page = QueryBuilder::for($this->scoped()->select('purchase_orders.*')->selectRaw("{$total} as total")->with('supplier:id,name')->withCount('purchaseOrderLines'))
            ->allowedFilters(AllowedFilter::exact('status'), AllowedFilter::exact('supplier_id'), AllowedFilter::exact('branch_id'), AllowedFilter::partial('po_no'),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('ordered_at', '>=', $v)), AllowedFilter::callback('to', fn ($q, $v) => $q->where('ordered_at', '<=', $v)),
                AllowedFilter::callback('open', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereIn('status', ['draft', 'sent', 'partially_received']) : $q))
            ->allowedSorts('ordered_at', 'po_no', 'status', 'expected_at')->defaultSort('-ordered_at')
            ->paginate($this->perPage($request))->withQueryString();

        $page->through(fn (PurchaseOrder $p) => $this->row($p) + ['total' => (string) $p->total, 'lines_count' => $p->purchase_order_lines_count]);

        return response()->json($page);
    }

    public function show(string $po): JsonResponse
    {
        $p = $this->scoped()->with('supplier:id,name')->findOrFail($po);
        $lines = PurchaseOrderLine::query()->where('purchase_order_id', $p->id)->join('items', 'items.id', '=', 'purchase_order_lines.item_id')->get(['purchase_order_lines.*', 'items.name as item_name', 'items.sku', 'items.uom']);
        $received = DB::table('stock_batches')->forCompany()->whereIn('purchase_order_line_id', $lines->pluck('id'))->groupBy('purchase_order_line_id')->selectRaw('purchase_order_line_id, sum(quantity_received) as q')->pluck('q', 'purchase_order_line_id');
        $grns = DB::table('goods_receipts')->forCompany()->where('purchase_order_id', $p->id)->orderByDesc('received_at')->get(['id', 'grn_no', 'received_at', 'supplier_invoice_no']);

        return response()->json(['data' => $this->row($p) + ['notes' => $p->notes, 'lines' => $lines->map(fn ($l) => [
            'id' => $l->id, 'item_id' => $l->item_id, 'item' => $l->item_name, 'sku' => $l->sku, 'uom' => $l->uom, 'qty_ordered' => (string) (float) $l->qty_ordered, 'unit_cost' => (string) $l->unit_cost,
            'qty_received' => (string) (float) ($received[$l->id] ?? 0),
        ])->values(), 'receipts' => $grns]]);
    }

    public function store(Request $request): JsonResponse
    {
        $branch = app(CurrentTenant::class)->branchId();
        abort_if($branch === null, 422, 'Pick a branch first (branch switcher), then create the order.');
        $d = $request->validate($this->rules());

        $po = DB::transaction(function () use ($d, $request, $branch) {
            $po = PurchaseOrder::query()->create(['po_no' => $this->numbers->next('purchase_order', $branch), 'supplier_id' => $d['supplier_id'], 'expected_at' => $d['expected_at'] ?? null, 'notes' => $d['notes'] ?? null, 'created_by' => $request->user()->id]);
            $this->syncLines($po, $d['lines']);

            return $po;
        });
        $this->auditAction('purchase_order_created', 'purchase_order', $po->id, $po->branch_id, ['po_no' => $po->po_no]);

        return $this->ok('Purchase order created.', ['id' => $po->id, 'po_no' => $po->po_no], 201);
    }

    public function update(Request $request, string $po): JsonResponse
    {
        $p = $this->scoped()->findOrFail($po);
        if ($p->status !== 'draft') {
            return response()->json(['message' => 'Only a draft order can be edited.', 'reason' => 'po_not_draft'], 409);
        }
        $d = $request->validate($this->rules());

        DB::transaction(function () use ($p, $d) {
            $p->fill(['supplier_id' => $d['supplier_id'], 'expected_at' => $d['expected_at'] ?? null, 'notes' => $d['notes'] ?? null])->save();
            PurchaseOrderLine::query()->where('purchase_order_id', $p->id)->delete();
            $this->syncLines($p, $d['lines']);
        });

        return $this->ok('Purchase order saved.');
    }

    public function send(Request $request, string $po): JsonResponse
    {
        $p = $this->scoped()->findOrFail($po);
        if ($p->status !== 'draft') {
            return response()->json(['message' => 'Only a draft order can be sent.', 'reason' => 'po_not_draft'], 409);
        }
        $p->forceFill(['status' => 'sent', 'approved_by' => $request->user()->id])->save();
        $this->auditAction('purchase_order_sent', 'purchase_order', $p->id, $p->branch_id);

        return $this->ok('Order marked as sent to the supplier.');
    }

    public function cancel(string $po): JsonResponse
    {
        $p = $this->scoped()->findOrFail($po);
        if (! in_array($p->status, ['draft', 'sent'], true)) {
            return response()->json(['message' => 'An order that has received stock cannot be cancelled.', 'reason' => 'po_not_cancellable'], 409);
        }
        $p->forceFill(['status' => 'cancelled'])->save();
        $this->auditAction('purchase_order_cancelled', 'purchase_order', $p->id, $p->branch_id);

        return $this->ok('Order cancelled.');
    }

    public function receive(Request $request, string $po): JsonResponse
    {
        $p = $this->scoped()->findOrFail($po);
        $d = $request->validate([
            'supplier_invoice_no' => ['nullable', 'string', 'max:60'], 'notes' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:200'], 'lines.*.line_id' => ['required', 'uuid'], 'lines.*.qty' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'lines.*.batch_no' => ['required', 'string', 'max:60'], 'lines.*.expiry_date' => ['nullable', 'date', 'after:today'], 'lines.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);

        $grn = app(CurrentTenant::class)->runAs($this->companyId(), $p->branch_id, fn () => $this->stock->receive($p, $d['lines'], $request->user(), $d['supplier_invoice_no'] ?? null, $d['notes'] ?? null));

        return $this->ok("Goods received: {$grn->grn_no}.", ['grn_no' => $grn->grn_no, 'status' => $p->refresh()->status], 201);
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        $c = $this->companyId();

        return [
            'supplier_id' => ['required', 'uuid', Rule::exists('suppliers', 'id')->where('company_id', $c)->whereNull('deleted_at')], 'expected_at' => ['nullable', 'date', 'after_or_equal:today'], 'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'], 'lines.*.item_id' => ['required', 'uuid', 'distinct', Rule::exists('items', 'id')->where('company_id', $c)->whereNull('deleted_at')],
            'lines.*.qty_ordered' => ['required', 'numeric', 'gt:0', 'max:99999999'], 'lines.*.unit_cost' => ['required', 'numeric', 'min:0', 'max:99999999'],
        ];
    }

    private function syncLines(PurchaseOrder $po, array $lines): void
    {
        foreach ($lines as $l) {
            PurchaseOrderLine::query()->create(['purchase_order_id' => $po->id, 'item_id' => $l['item_id'], 'qty_ordered' => $l['qty_ordered'], 'unit_cost' => $l['unit_cost']]);
        }
    }

    /** @return array<string, mixed> */
    private function row(PurchaseOrder $p): array
    {
        return ['id' => $p->id, 'po_no' => $p->po_no, 'status' => $p->status, 'supplier_id' => $p->supplier_id, 'supplier' => $p->supplier?->name, 'ordered_at' => $p->ordered_at?->toDateString(), 'expected_at' => $p->expected_at?->toDateString(), 'branch_id' => $p->branch_id];
    }
}
