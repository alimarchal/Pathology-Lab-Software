<?php

namespace App\Http\Controllers\Admin;

use App\Models\Inventory\Item;
use App\Models\Inventory\StockBatch;
use App\Services\Admin\StockService;
use App\Support\Perf\Pagination;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** Stock: per-item on-hand with low-stock / expiry flags, batches with expiry, the movements ledger, adjustments, alerts. */
class InventoryController extends AdminController
{
    public function __construct(private readonly StockService $stock) {}

    /** @return list<string> branches the user may see */
    private function branches(Request $request): array
    {
        $ids = app(CurrentTenant::class)->accessibleBranchIds();
        $want = $request->query('filter')['branch_id'] ?? null;

        return is_string($want) && in_array($want, $ids, true) ? [$want] : $ids;
    }

    /** Items with on-hand (sum of the user's branches), nearest expiry and a status: out | low | expiring | ok. */
    public function stock(Request $request): JsonResponse
    {
        $b = $this->branches($request);
        $in = "'".implode("','", array_map(fn ($x) => preg_replace('/[^0-9a-f-]/i', '', $x), $b))."'";
        $soon = now()->addDays((int) config('lab.stock.expiry_warning_days', 30))->toDateString();
        $on = "(select coalesce(sum(sb.quantity_on_hand),0) from stock_batches sb where sb.item_id = items.id and sb.branch_id in ({$in}) and sb.is_quarantined = false and (sb.expiry_date is null or sb.expiry_date >= current_date))";
        $exp = "(select min(sb.expiry_date) from stock_batches sb where sb.item_id = items.id and sb.branch_id in ({$in}) and sb.quantity_on_hand > 0)";

        $query = Item::query()->where('items.is_active', true)->select('items.*')->selectRaw("{$on} as on_hand")->selectRaw("{$exp} as nearest_expiry")->with('preferredSupplier:id,name');

        $page = QueryBuilder::for($query)
            ->allowedFilters(AllowedFilter::partial('name'), AllowedFilter::partial('sku'), AllowedFilter::exact('category'), AllowedFilter::exact('preferred_supplier_id'),
                AllowedFilter::callback('branch_id', fn ($q, $v) => $q),
                AllowedFilter::callback('search', fn ($q, $v) => $q->where(fn ($w) => $w->where('items.name', 'ilike', "%{$v}%")->orWhere('items.sku', 'ilike', "%{$v}%"))),
                AllowedFilter::callback('low', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereRaw("{$on} <= items.reorder_level") : $q),
                AllowedFilter::callback('expiring', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereRaw("{$exp} <= ?", [$soon]) : $q),
                // the segmented choice of the stock list: one value instead of two switches
                AllowedFilter::callback('state', fn ($q, $v) => match ($v) {
                    'low' => $q->whereRaw("{$on} <= items.reorder_level"), 'expiring' => $q->whereRaw("{$exp} <= ?", [$soon]), default => $q,
                }))
            ->allowedSorts('name', 'sku', 'on_hand', 'nearest_expiry')->defaultSort('name')
            ->paginate($this->perPage($request))->withQueryString();

        $page->through(function (Item $i) use ($soon) {
            $on = (float) $i->on_hand;
            $status = $on <= 0 ? 'out' : ($on <= (float) $i->reorder_level ? 'low' : (($i->nearest_expiry !== null && $i->nearest_expiry <= $soon) ? 'expiring' : 'ok'));

            return ['id' => $i->id, 'sku' => $i->sku, 'name' => $i->name, 'category' => $i->category, 'uom' => $i->uom, 'reorder_level' => (string) $i->reorder_level, 'reorder_qty' => (string) $i->reorder_qty,
                'on_hand' => rtrim(rtrim(number_format($on, 3, '.', ''), '0'), '.') ?: '0', 'nearest_expiry' => $i->nearest_expiry, 'status' => $status, 'supplier' => $i->preferredSupplier?->name];
        });

        return response()->json($page);
    }

    /** Low-stock and expiry lists (also feeds the dashboard counters and the bell). */
    public function alerts(Request $request): JsonResponse
    {
        return response()->json(['data' => self::alertData($this->branches($request))]);
    }

    /** @param  list<string>  $branchIds @return array<string, mixed> */
    public static function alertData(array $branchIds, int $limit = 10): array
    {
        $days = (int) config('lab.stock.expiry_warning_days', 30);
        $low = DB::table('items as i')->leftJoin('stock_batches as sb', fn ($j) => $j->on('sb.item_id', '=', 'i.id')->whereIn('sb.branch_id', $branchIds)->where('sb.is_quarantined', false)->whereRaw('(sb.expiry_date is null or sb.expiry_date >= current_date)'))
            ->where('i.company_id', app(CurrentTenant::class)->companyId())->where('i.is_active', true)->whereNull('i.deleted_at')->groupBy('i.id', 'i.name', 'i.sku', 'i.reorder_level', 'i.uom')
            ->havingRaw('coalesce(sum(sb.quantity_on_hand),0) <= i.reorder_level')->orderByRaw('coalesce(sum(sb.quantity_on_hand),0)')
            ->get(['i.id', 'i.name', 'i.sku', 'i.uom', 'i.reorder_level', DB::raw('coalesce(sum(sb.quantity_on_hand),0) as on_hand')]);

        $expiring = DB::table('stock_batches as sb')->forCompany()->join('items as i', 'i.id', '=', 'sb.item_id')->whereIn('sb.branch_id', $branchIds)->where('sb.quantity_on_hand', '>', 0)->whereNotNull('sb.expiry_date')
            ->where('sb.expiry_date', '<=', now()->addDays($days)->toDateString())->orderBy('sb.expiry_date')->limit(200)
            ->get(['sb.id', 'i.name', 'sb.batch_no', 'sb.expiry_date', 'sb.quantity_on_hand', DB::raw('(sb.expiry_date < current_date) as expired')]);

        return [
            'low_count' => $low->count(), 'expiring_count' => $expiring->where('expired', false)->count(), 'expired_count' => $expiring->where('expired', true)->count(), 'warning_days' => $days,
            'low' => $low->take($limit)->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'sku' => $r->sku, 'uom' => $r->uom, 'on_hand' => (string) (float) $r->on_hand, 'reorder_level' => (string) (float) $r->reorder_level])->values(),
            'expiring' => $expiring->take($limit)->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'batch_no' => $r->batch_no, 'expiry_date' => $r->expiry_date, 'quantity' => (string) (float) $r->quantity_on_hand, 'expired' => (bool) $r->expired])->values(),
        ];
    }

    public function batches(Request $request): JsonResponse
    {
        $q = StockBatch::allBranches()->whereIn('stock_batches.branch_id', app(CurrentTenant::class)->accessibleBranchIds())->with(['item:id,name,sku,uom', 'branch:id,name']);

        $today = now()->toDateString();
        $soon = now()->addDays((int) config('lab.stock.expiry_warning_days', 30))->toDateString();

        $page = QueryBuilder::for($q)
            ->allowedFilters(AllowedFilter::exact('item_id'), AllowedFilter::exact('branch_id'), AllowedFilter::partial('batch_no'), AllowedFilter::exact('is_quarantined'),
                AllowedFilter::callback('has_stock', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('quantity_on_hand', '>', 0) : $q),
                AllowedFilter::callback('expired', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereNotNull('expiry_date')->where('expiry_date', '<', now()->toDateString()) : $q),
                // same definitions as alertData(): only batches that still hold stock
                AllowedFilter::callback('state', fn ($q, $v) => match ($v) {
                    'usable' => $q->where('quantity_on_hand', '>', 0)->where('is_quarantined', false)->where(fn ($w) => $w->whereNull('expiry_date')->orWhere('expiry_date', '>=', $today)),
                    'expiring' => $q->where('quantity_on_hand', '>', 0)->whereBetween('expiry_date', [$today, $soon]),
                    'expired' => $q->where('quantity_on_hand', '>', 0)->where('expiry_date', '<', $today),
                    'quarantined' => $q->where('is_quarantined', true), default => $q,
                }),
                AllowedFilter::callback('expiry_from', fn ($q, $v) => $q->where('expiry_date', '>=', $v)), AllowedFilter::callback('expiry_to', fn ($q, $v) => $q->where('expiry_date', '<=', $v)),
                AllowedFilter::callback('search', fn ($q, $v) => $q->where(fn ($w) => $w->where('batch_no', 'ilike', "%{$v}%")->orWhereHas('item', fn ($i) => $i->where('name', 'ilike', "%{$v}%")->orWhere('sku', 'ilike', "%{$v}%")))))
            ->allowedSorts('expiry_date', 'quantity_on_hand', 'received_at', 'batch_no')->defaultSort('expiry_date')
            ->paginate($this->perPage($request))->withQueryString();

        $page->through(fn (StockBatch $b) => [
            'id' => $b->id, 'item_id' => $b->item_id, 'item' => $b->item?->name, 'sku' => $b->item?->sku, 'uom' => $b->item?->uom, 'branch' => $b->branch?->name, 'batch_no' => $b->batch_no,
            'expiry_date' => $b->expiry_date?->toDateString(), 'quantity_received' => (string) (float) $b->quantity_received, 'quantity_on_hand' => (string) (float) $b->quantity_on_hand, 'unit_cost' => (string) $b->unit_cost,
            'is_quarantined' => $b->is_quarantined, 'expired' => $b->expiry_date !== null && $b->expiry_date->isPast() && ! $b->expiry_date->isToday(),
        ]);

        return response()->json($page);
    }

    public function movements(Request $request): JsonResponse
    {
        $ids = app(CurrentTenant::class)->accessibleBranchIds();
        $q = DB::table('stock_movements as m')->join('stock_batches as sb', 'sb.id', '=', 'm.batch_id')->join('items as i', 'i.id', '=', 'sb.item_id')->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.company_id', $this->companyId())->whereIn('sb.branch_id', $ids)->select('m.id', 'm.moved_at', 'm.movement_type', 'm.quantity', 'm.unit_cost', 'm.note', 'm.reference_type', 'sb.batch_no', 'i.name as item', 'i.sku', 'i.uom', 'u.name as user');

        // the ledger is partitioned by month/year: always bound the date range so only recent partitions are touched
        $from = $request->query('filter')['from'] ?? now()->subDays(90)->toDateString();
        $to = $request->query('filter')['to'] ?? null;
        $q->where('m.moved_at', '>=', Carbon::parse($from)->startOfDay());
        if ($to) {
            $q->where('m.moved_at', '<', Carbon::parse($to)->addDay()->startOfDay());
        }

        foreach (['item_id' => 'sb.item_id', 'batch_id' => 'm.batch_id', 'type' => 'm.movement_type', 'user_id' => 'm.user_id', 'branch_id' => 'sb.branch_id'] as $key => $col) {
            $v = $request->query('filter')[$key] ?? null;
            if (is_string($v) && $v !== '') {
                $q->where($col, $v);
            }
        }
        foreach (array_keys((array) $request->query('filter', [])) as $k) {
            if (! in_array($k, ['from', 'to', 'item_id', 'batch_id', 'type', 'user_id', 'branch_id'], true)) {
                throw ValidationException::withMessages(['filter' => ["Filter [{$k}] is not allowed."]]);
            }
        }

        $dir = str_starts_with((string) $request->query('sort', '-moved_at'), '-') ? 'desc' : 'asc';
        $cap = [];
        $page = $q->orderBy('m.moved_at', $dir)->orderBy('m.id', $dir)->paginate($this->perPage($request, 50), ['*'], 'page', null, Pagination::cappedTotal($q, $cap))->withQueryString();
        $page->through(fn ($r) => ['id' => $r->id, 'moved_at' => Carbon::parse($r->moved_at)->toIso8601String(), 'type' => $r->movement_type, 'quantity' => (string) (float) $r->quantity, 'unit_cost' => (string) $r->unit_cost,
            'note' => $r->note, 'item' => $r->item, 'sku' => $r->sku, 'uom' => $r->uom, 'batch_no' => $r->batch_no, 'user' => $r->user, 'reference_type' => $r->reference_type]);

        return response()->json($page);
    }

    public function adjust(Request $request, string $batch): JsonResponse
    {
        $b = StockBatch::allBranches()->whereIn('branch_id', app(CurrentTenant::class)->accessibleBranchIds())->findOrFail($batch);
        $d = $request->validate(['type' => ['required', 'in:issue,wastage,adjustment,supplier_return'], 'quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'direction' => ['required_if:type,adjustment', 'in:1,-1'], 'note' => ['required_if:type,adjustment,wastage', 'nullable', 'string', 'max:255']]);

        // adjustments and wastage change books without a physical hand-over: they need the stronger permission
        if (in_array($d['type'], ['adjustment', 'wastage', 'supplier_return'], true)) {
            abort_unless($request->user()->can('stock.adjust'), 403, 'You need permission to adjust stock.');
        }

        $b = $this->stock->move($b, $d['type'], (float) $d['quantity'], $request->user(), $d['note'] ?? null, (int) ($d['direction'] ?? 1));

        return $this->ok('Stock updated.', ['id' => $b->id, 'quantity_on_hand' => (string) (float) $b->quantity_on_hand]);
    }

    public function quarantine(Request $request, string $batch): JsonResponse
    {
        $b = StockBatch::allBranches()->whereIn('branch_id', app(CurrentTenant::class)->accessibleBranchIds())->findOrFail($batch);
        $d = $request->validate(['on' => ['required', 'boolean']]);
        $this->stock->quarantine($b, (bool) $d['on']);

        return $this->ok($d['on'] ? 'Batch quarantined.' : 'Batch released.');
    }

    public function opening(Request $request): JsonResponse
    {
        $branch = app(CurrentTenant::class)->branchId();
        abort_if($branch === null, 422, 'Pick a branch first (branch switcher), then add opening stock.');

        $d = $request->validate(['item_id' => ['required', 'uuid', Rule::exists('items', 'id')->where('company_id', $this->companyId())->whereNull('deleted_at')], 'batch_no' => ['required', 'string', 'max:60'],
            'expiry_date' => ['nullable', 'date'], 'quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'], 'unit_cost' => ['sometimes', 'numeric', 'min:0', 'max:99999999']]);
        $b = $this->stock->opening($d + ['unit_cost' => $d['unit_cost'] ?? 0], $request->user(), $branch);

        return $this->ok('Opening stock added.', ['id' => $b->id], 201);
    }
}
