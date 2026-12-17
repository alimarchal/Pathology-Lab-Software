<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Billing\Invoice;
use App\Models\Billing\Payment;
use App\Models\Order\Order;
use App\Models\Order\Sample;
use App\Services\Reports\Print\DocumentPrinter;
use App\Services\Reports\Print\PrintableTable;
use App\Services\Reports\Print\PrintDataBuilder;
use App\Services\Reports\ReportAudit;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/** Non-report prints: invoice (A4), receipt (80 mm), sample labels, generic table print. */
class PrintController extends Controller
{
    public function __construct(private readonly DocumentPrinter $printer, private readonly PrintDataBuilder $data, private readonly ReportAudit $audit) {}

    public function invoice(string $invoice): Response
    {
        $inv = Invoice::query()->findOrFail($invoice);
        $this->audit->custom((string) $inv->company_id, (string) $inv->branch_id, 'invoice_printed', $inv->getMorphClass(), (string) $inv->getKey());

        return ReportsController::pdfResponse($this->printer->invoice($this->data->invoice($inv))['pdf'], $inv->invoice_no.'.pdf', false);
    }

    /** Receipt of one payment, or (invoice) a summary receipt of everything paid on the invoice. */
    public function receipt(Request $request): Response
    {
        $request->validate(['payment_id' => ['nullable', 'uuid'], 'invoice_id' => ['nullable', 'uuid', 'required_without:payment_id']]);
        $payment = $request->filled('payment_id') ? Payment::query()->findOrFail($request->string('payment_id')) : null;
        $inv = Invoice::query()->findOrFail($payment?->invoice_id ?? $request->string('invoice_id'));
        $this->audit->custom((string) $inv->company_id, (string) $inv->branch_id, 'receipt_printed', $inv->getMorphClass(), (string) $inv->getKey());

        return ReportsController::pdfResponse($this->printer->receipt($this->data->receipt($inv, $payment))['pdf'], 'receipt-'.$inv->invoice_no.'.pdf', false);
    }

    public function labels(Request $request): Response
    {
        $data = $request->validate(['order_id' => ['nullable', 'uuid', 'required_without:sample_ids'], 'sample_ids' => ['nullable', 'array', 'max:50', 'required_without:order_id'], 'sample_ids.*' => ['uuid']]);
        $samples = Sample::query()->with('sampleType:id,name,code')->when(isset($data['order_id']), fn ($q) => $q->where('order_id', $data['order_id']))->when(isset($data['sample_ids']), fn ($q) => $q->whereIn('id', $data['sample_ids']))->get();
        abort_if($samples->isEmpty(), 404);

        $order = Order::query()->with('patient:id,name,mrn')->findOrFail($samples->first()->order_id);

        return ReportsController::pdfResponse($this->printer->labels($this->data->labels($samples, $order))['pdf'], 'labels.pdf', false);
    }

    /** POST title, filters{label:value}, columns[{key,label,align,width}], rows[...] : the generic "print this list" for every tabular screen. */
    public function table(Request $request, PrintableTable $table): Response
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'], 'filters' => ['nullable', 'array', 'max:20'], 'filters.*' => ['nullable'],
            'columns' => ['required', 'array', 'min:1', 'max:16'], 'columns.*.key' => ['required', 'string', 'max:60'], 'columns.*.label' => ['required', 'string', 'max:60'],
            'columns.*.align' => ['nullable', 'in:left,right,center'], 'columns.*.width' => ['nullable', 'numeric', 'min:0.3', 'max:10'],
            'rows' => ['present', 'array', 'max:'.config('reports.print.max_rows', 5000)], 'orientation' => ['nullable', 'in:auto,P,L'],
        ]);

        try {
            $out = $table->render($data['title'], $data['filters'] ?? [], $data['columns'], $data['rows'], ['orientation' => $data['orientation'] ?? 'auto', 'lab_name' => $request->user()->company?->name, 'generated_by' => $request->user()->name]);
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        return ReportsController::pdfResponse($out['pdf'], str($data['title'])->slug().'.pdf', false);
    }
}
