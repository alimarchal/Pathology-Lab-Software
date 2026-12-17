<?php

namespace App\Services\Reports\Print;

use App\Models\Billing\Invoice;
use App\Models\Billing\Payment;
use App\Models\Order\Order;
use App\Models\Order\Sample;
use App\Models\Party\Patient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Database side of the non-report prints (the renderers in DocumentPrinter only see arrays). Explicit company filters on every raw query. */
class PrintDataBuilder
{
    /** @return array<string, mixed> */
    private function lab(string $companyId, ?string $branchId): array
    {
        $c = DB::table('companies')->where('id', $companyId)->first(['name']);
        $b = $branchId ? DB::table('branches')->where('company_id', $companyId)->where('id', $branchId)->first(['name', 'address', 'city', 'phone']) : null;

        return ['name' => $c->name ?? '', 'address' => trim(($b->address ?? '').' '.($b->city ?? '')), 'phone' => $b->phone ?? ''];
    }

    /** @return array<string, mixed> */
    public function invoice(Invoice $inv): array
    {
        // Eloquent (not DB::table): the phone is encrypted at rest and only the model cast decrypts it
        $patient = $inv->patient_id ? Patient::query()->withoutGlobalScopes()->where('company_id', $inv->company_id)->find($inv->patient_id, ['id', 'name', 'mrn', 'phone']) : null;
        $items = DB::table('invoice_items')->where('company_id', $inv->company_id)->where('invoice_id', $inv->getKey())->orderBy('id')->get();
        $inv->refresh();

        return [
            'lab' => $this->lab((string) $inv->company_id, (string) $inv->branch_id), 'invoice_no' => $inv->invoice_no, 'date' => ($inv->issued_at ?? $inv->created_at)?->format('d-M-Y'),
            'due_date' => $inv->due_date?->format('d-M-Y'), 'status' => $inv->status, 'patient' => ['name' => $patient->name ?? '', 'mrn' => $patient->mrn ?? '', 'phone' => $patient->phone ?? ''],
            'items' => $items->map(fn ($i) => ['description' => $i->description, 'qty' => $i->quantity, 'unit_price' => $i->unit_price, 'discount' => $i->discount_amount, 'total' => $i->line_total])->all(),
            'subtotal' => $inv->subtotal, 'discount' => $inv->discount_total, 'tax' => $inv->tax_total, 'total' => $inv->total, 'paid' => $inv->amount_paid, 'balance' => $inv->balance, 'notes' => $inv->notes ?? '',
        ];
    }

    /** @return array<string, mixed> */
    public function receipt(Invoice $inv, ?Payment $payment): array
    {
        $d = $this->invoice($inv);
        $orderNo = $inv->order_id ? DB::table('orders')->where('company_id', $inv->company_id)->where('id', $inv->order_id)->value('order_no') : null;
        // an invoice-level receipt has no single payment: credit the cashier of the latest one
        $cashierPayment = $payment ?? Payment::query()->withoutGlobalScopes()->where('company_id', $inv->company_id)->where('invoice_id', $inv->getKey())->orderByDesc('received_at')->first();
        $cashier = $cashierPayment?->received_by ? DB::table('users')->where('company_id', $inv->company_id)->where('id', $cashierPayment->received_by)->value('name') : null;

        return [
            'lab' => $d['lab'], 'receipt_no' => $payment?->receipt_no ?? $inv->invoice_no, 'date' => ($payment?->received_at ?? now())->format('d-M-Y H:i'), 'order_no' => $orderNo, 'patient' => $d['patient']['name'],
            'items' => array_map(fn ($i) => ['name' => $i['description'], 'amount' => $i['total']], $d['items']), 'subtotal' => $d['subtotal'], 'discount' => $d['discount'], 'total' => $d['total'],
            'paid' => $payment?->amount ?? $d['paid'], 'balance' => $d['balance'], 'method' => $payment?->method, 'cashier' => $cashier ?? '',
        ];
    }

    /**
     * @param  Collection<int, Sample>  $samples
     * @return list<array<string, string>>
     */
    public function labels(Collection $samples, Order $order): array
    {
        return $samples->map(fn ($s) => [
            'barcode' => (string) $s->barcode, 'patient' => (string) ($order->patient?->name ?? ''), 'mrn' => (string) ($order->patient?->mrn ?? ''), 'order_no' => (string) $order->order_no,
            'sample_type' => (string) ($s->sampleType?->code ?? $s->sampleType?->name ?? ''), 'collected' => $s->collected_at?->format('d-M H:i') ?? '',
        ])->values()->all();
    }
}
