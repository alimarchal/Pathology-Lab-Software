<?php

namespace App\Services\Accounting\Posting;

use Illuminate\Support\Facades\DB;

/** Goods receipt (valued at the unit costs of its stock movements): Dr inventory; Cr accounts payable (supplier, receipt reference). */
class GoodsReceiptPoster extends SourcePoster
{
    public function type(): string
    {
        return 'goods_receipt';
    }

    public function state(string $companyId, string $id, bool $posted): ?SourceState
    {
        $g = DB::table('goods_receipts')->where('company_id', $companyId)->where('id', $id)->first();
        if ($g === null) {
            return null;
        }

        $state = new SourceState($g->branch_id, $this->day($companyId, $g->received_at), 'PU', 'received', "Goods receipt {$g->grn_no}".($g->supplier_invoice_no ? " (supplier invoice {$g->supplier_invoice_no})" : ''), $g->grn_no);
        $total = 0;
        foreach (DB::table('stock_movements')->where('company_id', $companyId)->where('reference_type', 'goods_receipt')->where('reference_id', $id)->where('movement_type', 'receipt')->get(['quantity', 'unit_cost']) as $m) {
            $total += $this->cents(abs((float) $m->quantity) * (float) $m->unit_cost);
        }

        $state->add($this->roles->accountId($companyId, 'inventory'), $total);
        $state->add($this->roles->accountId($companyId, 'ap'), -$total, null, null, $this->parties->forEntity($companyId, 'supplier', $g->supplier_id), 'goods_receipt', $id);

        return $state;
    }
}
