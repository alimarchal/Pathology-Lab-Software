<?php

namespace App\Services\Admin;

use App\Events\Accounting\AccountingSourceChanged;
use App\Exceptions\LabRuleViolation;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseOrderLine;
use App\Models\Inventory\StockBatch;
use App\Models\User;
use App\Services\Accounting\LedgerChainService;
use App\Services\AuditLogger;
use App\Services\NumberSequenceService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stock rules in one place. Every change = one append-only `stock_movements` row + the batch cache (`quantity_on_hand`) updated under a row
 * lock in the same transaction; the CHECK constraint makes negative stock impossible even under concurrency, and this class reports it nicely.
 */
class StockService
{
    public const OUT = ['issue', 'wastage', 'supplier_return'];

    public function __construct(private readonly NumberSequenceService $numbers, private readonly AuditLogger $audit) {}

    /** Add or remove stock of one batch. $quantity is always positive; the type decides the sign (adjustment uses $direction). */
    public function move(StockBatch $batch, string $type, float $quantity, User $by, ?string $note = null, int $direction = 1, ?string $refType = null, ?string $refId = null): StockBatch
    {
        if ($quantity <= 0) {
            throw new LabRuleViolation('Quantity must be greater than zero.', 'invalid_quantity');
        }

        return DB::transaction(function () use ($batch, $type, $quantity, $by, $note, $direction, $refType, $refId) {
            app(LedgerChainService::class)->queue();
            $locked = StockBatch::allBranches()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            $signed = in_array($type, self::OUT, true) ? -$quantity : ($type === 'adjustment' ? $direction * $quantity : $quantity);

            if ($signed < 0 && $locked->is_quarantined && $type === 'issue') {
                throw new LabRuleViolation('This batch is quarantined and cannot be issued.', 'batch_quarantined');
            }
            if ((float) $locked->quantity_on_hand + $signed < 0) {
                throw new LabRuleViolation('Not enough stock: only '.rtrim(rtrim((string) $locked->quantity_on_hand, '0'), '.').' on hand in this batch.', 'insufficient_stock', 409);
            }

            $this->record($locked, $type, $signed, $by, $note, $refType, $refId);
            $locked->forceFill(['quantity_on_hand' => (float) $locked->quantity_on_hand + $signed])->save();

            return $locked->refresh();
        });
    }

    /**
     * Several batches in ONE transaction (e.g. a kit issue that touches two reagents). The batches are locked in a fixed order (by id), whatever order the caller
     * lists them in, so two operations that touch the same batches in opposite orders queue up instead of deadlocking (PostgreSQL would abort one with 40P01).
     * Use this whenever one business action moves more than one batch.
     *
     * @param  list<array{batch: StockBatch, type: string, quantity: float|int|string, note?: ?string}>  $moves
     * @return list<StockBatch>
     */
    public function moveMany(array $moves, User $by): array
    {
        usort($moves, fn (array $x, array $y) => strcmp((string) $x['batch']->id, (string) $y['batch']->id));

        return DB::transaction(fn () => array_map(fn (array $m) => $this->move($m['batch'], $m['type'], (float) $m['quantity'], $by, $m['note'] ?? null), $moves));
    }

    public function quarantine(StockBatch $batch, bool $on): StockBatch
    {
        $batch->forceFill(['is_quarantined' => $on])->save();

        return $batch;
    }

    /**
     * Opening balance for an item in the current branch (creates or tops up the batch).
     *
     * @param  array{item_id: string, batch_no: string, expiry_date: ?string, quantity: float|string, unit_cost: float|string}  $d
     */
    public function opening(array $d, User $by, string $branchId): StockBatch
    {
        return DB::transaction(function () use ($d, $by, $branchId) {
            app(LedgerChainService::class)->queue();
            $batch = $this->batchFor($branchId, $d['item_id'], $d['batch_no'], $d['expiry_date'] ?? null, (float) $d['unit_cost'], null, null);
            $this->record($batch, 'opening', (float) $d['quantity'], $by, 'Opening balance');
            $batch->forceFill(['quantity_on_hand' => (float) $batch->quantity_on_hand + (float) $d['quantity'], 'quantity_received' => (float) $batch->quantity_received + (float) $d['quantity']])->save();

            return $batch->refresh();
        });
    }

    /**
     * Goods receipt against a purchase order (full or partial).
     *
     * @param  list<array{line_id: string, qty: float|string, batch_no: string, expiry_date?: ?string, unit_cost?: float|string|null}>  $lines
     */
    public function receive(PurchaseOrder $po, array $lines, User $by, ?string $invoiceNo, ?string $notes): GoodsReceipt
    {
        if (! in_array($po->status, ['sent', 'partially_received'], true)) {
            throw new LabRuleViolation('Only an order that was sent to the supplier can be received.', 'po_not_receivable');
        }

        return DB::transaction(function () use ($po, $lines, $by, $invoiceNo, $notes) {
            app(LedgerChainService::class)->queue();
            $po = PurchaseOrder::query()->whereKey($po->id)->lockForUpdate()->firstOrFail();
            $poLines = PurchaseOrderLine::query()->where('purchase_order_id', $po->id)->get()->keyBy('id');
            $already = DB::table('stock_batches')->forCompany()->whereIn('purchase_order_line_id', $poLines->keys())->groupBy('purchase_order_line_id')->selectRaw('purchase_order_line_id, sum(quantity_received) as q')->pluck('q', 'purchase_order_line_id');

            $grn = GoodsReceipt::query()->create([
                'grn_no' => $this->numbers->next('goods_receipt', $po->branch_id), 'purchase_order_id' => $po->id, 'supplier_id' => $po->supplier_id,
                'supplier_invoice_no' => $invoiceNo, 'received_at' => now(), 'received_by' => $by->id, 'notes' => $notes, 'branch_id' => $po->branch_id,
            ]);

            foreach ($lines as $l) {
                $line = $poLines->get($l['line_id']) ?? throw new LabRuleViolation('A received line does not belong to this order.', 'unknown_line');
                $qty = (float) $l['qty'];
                if ($qty <= 0) {
                    continue;
                }
                $open = (float) $line->qty_ordered - (float) ($already[$line->id] ?? 0);
                if ($qty > $open + 0.0005) {
                    throw new LabRuleViolation('Received quantity is more than the open quantity ('.rtrim(rtrim(number_format($open, 3, '.', ''), '0'), '.').').', 'over_receipt');
                }

                $cost = isset($l['unit_cost']) && $l['unit_cost'] !== '' ? (float) $l['unit_cost'] : (float) $line->unit_cost;
                $batch = $this->batchFor($po->branch_id, $line->item_id, $l['batch_no'], $l['expiry_date'] ?? null, $cost, $grn->id, $line->id);
                $this->record($batch, 'receipt', $qty, $by, "GRN {$grn->grn_no}", 'goods_receipt', $grn->id);
                $batch->forceFill(['quantity_on_hand' => (float) $batch->quantity_on_hand + $qty, 'quantity_received' => (float) $batch->quantity_received + $qty])->save();
            }

            $received = DB::table('stock_batches')->whereIn('purchase_order_line_id', $poLines->keys())->groupBy('purchase_order_line_id')->selectRaw('purchase_order_line_id, sum(quantity_received) as q')->pluck('q', 'purchase_order_line_id');
            $complete = $poLines->every(fn ($l) => (float) ($received[$l->id] ?? 0) + 0.0005 >= (float) $l->qty_ordered);
            $any = $received->sum() > 0;
            $po->forceFill(['status' => $complete ? 'received' : ($any ? 'partially_received' : $po->status)])->save();
            event(new AccountingSourceChanged((string) $grn->company_id, 'goods_receipt', $grn->id)); // accounting: Dr inventory, Cr payable

            $this->audit->custom($po->company_id, $po->branch_id, 'custom', 'purchase_order', $po->id, null, ['action' => 'goods_received', 'grn' => $grn->grn_no, 'status' => $po->status]);

            return $grn;
        });
    }

    /** Find the batch (branch + item + batch no) or create an empty one. A batch keeps one expiry: a different date needs a new batch no. */
    private function batchFor(string $branchId, string $itemId, string $batchNo, ?string $expiry, float $cost, ?string $grnId, ?string $lineId): StockBatch
    {
        $batch = StockBatch::allBranches()->where('branch_id', $branchId)->where('item_id', $itemId)->where('batch_no', $batchNo)->lockForUpdate()->first();

        if ($batch !== null) {
            if ($expiry !== null && $batch->expiry_date !== null && $batch->expiry_date->toDateString() !== substr($expiry, 0, 10)) {
                throw new LabRuleViolation("Batch {$batchNo} already exists with another expiry date. Use a new batch number.", 'batch_expiry_mismatch');
            }

            return $batch;
        }

        $tenant = app(CurrentTenant::class);

        return $tenant->runAs((string) $tenant->companyId(), $branchId, fn () => StockBatch::query()->create([
            'item_id' => $itemId, 'batch_no' => $batchNo, 'expiry_date' => $expiry, 'goods_receipt_id' => $grnId, 'purchase_order_line_id' => $lineId,
            'quantity_received' => 0, 'quantity_on_hand' => 0, 'unit_cost' => $cost, 'received_at' => now(), 'branch_id' => $branchId,
        ]));
    }

    private function record(StockBatch $batch, string $type, float $signed, User $by, ?string $note, ?string $refType = null, ?string $refId = null): void
    {
        $id = Str::uuid7()->toString();
        DB::table('stock_movements')->insert([
            'id' => $id, 'moved_at' => now(), 'company_id' => $batch->company_id, 'batch_id' => $batch->id, 'movement_type' => $type, 'quantity' => $signed,
            'unit_cost' => $batch->unit_cost, 'reference_type' => $refType, 'reference_id' => $refId, 'user_id' => $by->id, 'note' => $note === null ? null : mb_substr($note, 0, 255),
        ]);

        // accounting: receipts are posted per goods receipt, everything else per movement
        $refType === 'goods_receipt' || event(new AccountingSourceChanged((string) $batch->company_id, 'stock_movement', $id));
    }
}
