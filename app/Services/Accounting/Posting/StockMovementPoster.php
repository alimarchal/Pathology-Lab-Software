<?php

namespace App\Services\Accounting\Posting;

use Illuminate\Support\Facades\DB;

/**
 * Stock movements that are not part of a goods receipt, valued at the movement's unit cost:
 * consumption / issue: Dr reagent expense, Cr inventory. Wastage: Dr inventory adjustments, Cr inventory. Adjustment: inventory against adjustments.
 * Opening stock: Dr inventory, Cr opening balance equity. Supplier return: Dr payable (supplier), Cr inventory. Transfers go through stock in transit.
 */
class StockMovementPoster extends SourcePoster
{
    public function type(): string
    {
        return 'stock_movement';
    }

    public function state(string $companyId, string $id, bool $posted): ?SourceState
    {
        $m = DB::table('stock_movements as sm')->join('stock_batches as b', fn ($j) => $j->on('b.id', '=', 'sm.batch_id')->on('b.company_id', '=', 'sm.company_id'))
            ->leftJoin('goods_receipts as g', fn ($j) => $j->on('g.id', '=', 'b.goods_receipt_id')->on('g.company_id', '=', 'b.company_id'))
            ->where('sm.company_id', $companyId)->where('sm.id', $id)
            ->first(['sm.movement_type', 'sm.quantity', 'sm.unit_cost', 'sm.moved_at', 'sm.reference_type', 'sm.note', 'b.branch_id', 'b.batch_no', 'g.supplier_id']);
        if ($m === null) {
            return null;
        }

        $state = new SourceState($m->branch_id, $this->day($companyId, $m->moved_at), 'SJ', $m->movement_type, 'Stock '.str_replace('_', ' ', $m->movement_type)." (batch {$m->batch_no})");
        $value = $this->cents(abs((float) $m->quantity) * (float) $m->unit_cost);
        if ($value === 0 || ($m->movement_type === 'receipt' && $m->reference_type === 'goods_receipt')) {
            return $state; // valued at zero, or booked through its goods receipt
        }

        $inventory = $this->roles->accountId($companyId, 'inventory');
        $in = (float) $m->quantity > 0;

        match ($m->movement_type) {
            'opening' => $state->add($inventory, $value)->add($this->roles->accountId($companyId, 'opening_balance_equity'), -$value),
            'issue', 'consumption' => $state->add($this->roles->accountId($companyId, 'reagent_expense'), $value)->add($inventory, -$value),
            'wastage' => $state->add($this->roles->accountId($companyId, 'inventory_adjustment'), $value)->add($inventory, -$value),
            'supplier_return' => $state->add($m->supplier_id !== null ? $this->roles->accountId($companyId, 'ap') : $this->roles->accountId($companyId, 'inventory_adjustment'), $value, null, null, $m->supplier_id !== null ? $this->parties->forEntity($companyId, 'supplier', $m->supplier_id) : null)->add($inventory, -$value),
            'transfer_out' => $state->add($this->roles->accountId($companyId, 'inventory_transit'), $value)->add($inventory, -$value),
            'transfer_in' => $state->add($inventory, $value)->add($this->roles->accountId($companyId, 'inventory_transit'), -$value),
            default => $state->add($inventory, $in ? $value : -$value)->add($this->roles->accountId($companyId, 'inventory_adjustment'), $in ? -$value : $value), // adjustment, untied receipt
        };

        return $state;
    }
}
