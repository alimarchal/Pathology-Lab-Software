<?php

namespace App\Services\Lab;

use App\Models\Billing\Invoice;
use App\Support\Lab\ReferenceRangeSelector;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;

/** Plain data for the counter receipt / invoice print (the print module only lays it out). Patient identifiers other than name/MRN are not included. */
class ReceiptBuilder
{
    public function __construct(private CurrentTenant $tenant) {}

    /** @return array<string, mixed> */
    public function forInvoice(Invoice $invoice): array
    {
        $company = $invoice->company_id;
        $head = DB::table('invoices as i')->join('orders as o', 'o.id', '=', 'i.order_id')->join('branches as b', 'b.id', '=', 'i.branch_id')->leftJoin('patients as p', 'p.id', '=', 'i.patient_id')
            ->leftJoin('users as u', 'u.id', '=', 'i.created_by')
            ->where('i.company_id', $company)->where('i.id', $invoice->id)
            ->first(['o.order_no', 'o.ordered_at', 'o.priority', 'b.name as branch', 'b.code as branch_code', 'p.name as patient', 'p.mrn', 'p.sex', 'p.dob', 'u.name as cashier']);

        $lines = DB::table('invoice_items')->where('company_id', $company)->where('invoice_id', $invoice->id)->orderBy('order_item_id')->get(['description', 'quantity', 'unit_price', 'discount_amount', 'line_total']);
        $payments = DB::table('payments')->where('company_id', $company)->where('invoice_id', $invoice->id)->where('status', 'posted')->orderBy('received_at')->get(['receipt_no', 'method', 'amount', 'received_at', 'reference']);
        $samples = DB::table('samples as s')->join('sample_types as st', 'st.id', '=', 's.sample_type_id')->where('s.company_id', $company)->where('s.order_id', $invoice->order_id)->orderBy('s.barcode')->get(['s.barcode', 'st.name as sample_type']);

        return [
            'invoice_no' => $invoice->invoice_no, 'order_no' => $head->order_no, 'issued_at' => $invoice->issued_at?->toIso8601String(), 'branch' => $head->branch, 'branch_code' => $head->branch_code,
            'cashier' => $head->cashier,
            'patient' => ['name' => $head->patient, 'mrn' => $head->mrn, 'sex' => $head->sex, 'age_days' => $head->dob === null ? null : ReferenceRangeSelector::ageDays($head->dob, $head->ordered_at)],
            'lines' => $lines->map(fn ($l) => ['description' => $l->description, 'quantity' => (float) $l->quantity, 'unit_price' => $l->unit_price, 'discount' => $l->discount_amount, 'total' => $l->line_total])->all(),
            'totals' => ['subtotal' => $invoice->subtotal, 'discount' => $invoice->discount_total, 'tax' => $invoice->tax_total, 'total' => $invoice->total, 'paid' => $invoice->amount_paid, 'balance' => $invoice->balance],
            'payments' => $payments->map(fn ($p) => ['receipt_no' => $p->receipt_no, 'method' => $p->method, 'amount' => $p->amount, 'reference' => $p->reference, 'at' => $p->received_at])->all(),
            'samples' => $samples->map(fn ($s) => ['barcode' => $s->barcode, 'type' => $s->sample_type])->all(),
        ];
    }
}
