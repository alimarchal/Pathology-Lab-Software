<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Billing\Invoice;
use App\Models\Billing\Payment;
use App\Models\Order\Order;
use App\Models\Order\Sample;
use App\Models\Platform\Setting;
use App\Services\Account\UserPreferences;
use App\Services\Reports\Print\DocumentPrinter;
use App\Services\Reports\Print\InvoiceLayout;
use App\Services\Reports\Print\PrintableTable;
use App\Services\Reports\Print\PrintDataBuilder;
use App\Services\Reports\ReportAudit;
use App\Support\Lab\LabSettings;
use App\Support\Lab\SampleNumbering;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/** Non-report prints: invoice (A4), receipt (80 mm), sample labels, generic table print. */
class PrintController extends Controller
{
    public function __construct(private readonly DocumentPrinter $printer, private readonly PrintDataBuilder $data, private readonly ReportAudit $audit, private readonly UserPreferences $prefs) {}

    public function invoice(Request $request, string $invoice): Response
    {
        [$format, $mono, $download, $orientation] = $this->resolve($request, 'a4');
        $inv = Invoice::query()->findOrFail($invoice);
        $this->audit->custom((string) $inv->company_id, (string) $inv->branch_id, 'invoice_printed', $inv->getMorphClass(), (string) $inv->getKey(), null, ['format' => $format, 'colour_mode' => $mono ? 'mono' : 'colour', 'download' => $download]);

        return ReportsController::pdfResponse($this->printer->invoice(self::turned($this->data->invoice($inv), $orientation), $format, $mono)['pdf'], $inv->invoice_no.'.pdf', $download);
    }

    /** Receipt of one payment, or (invoice) a summary receipt of everything paid on the invoice. Thermal roll unless another format is asked for. */
    public function receipt(Request $request): Response
    {
        $request->validate(['payment_id' => ['nullable', 'uuid'], 'invoice_id' => ['nullable', 'uuid', 'required_without:payment_id']]);
        [$format, $mono, $download, $orientation] = $this->resolve($request, 'thermal');
        $payment = $request->filled('payment_id') ? Payment::query()->findOrFail($request->string('payment_id')) : null;
        $inv = Invoice::query()->findOrFail($payment?->invoice_id ?? $request->string('invoice_id'));
        $this->audit->custom((string) $inv->company_id, (string) $inv->branch_id, 'receipt_printed', $inv->getMorphClass(), (string) $inv->getKey(), null, ['format' => $format, 'colour_mode' => $mono ? 'mono' : 'colour', 'download' => $download]);

        return ReportsController::pdfResponse($this->printer->receipt(self::turned($this->data->receipt($inv, $payment), $orientation), $format, $mono)['pdf'], 'receipt-'.$inv->invoice_no.'.pdf', $download);
    }

    /**
     * Paper format, colour mode and download flag of one print request.
     *   format       thermal|a5|a4, else the person's last choice (user preferences), else the lab default (`print.default_format`), else $fallback
     *   colour_mode  colour|mono; an explicit value always wins; `for=print` (the Print buttons) uses the lab default `print.colour_mode`; electronic copies stay colour
     *   orientation  portrait|landscape for A4 / A5, else the lab default (`print.orientation`)
     *   download=1   attachment instead of inline
     *
     * @return array{0: string, 1: bool, 2: bool, 3: string}
     */
    private function resolve(Request $request, string $fallback): array
    {
        $data = $request->validate([
            'format' => ['sometimes', 'string', Rule::in(InvoiceLayout::FORMATS)], 'colour_mode' => ['sometimes', 'string', Rule::in(InvoiceLayout::COLOUR_MODES)],
            'orientation' => ['sometimes', 'string', Rule::in(InvoiceLayout::ORIENTATIONS)],
            'for' => ['sometimes', 'string', Rule::in(['print', 'view', 'download'])], 'download' => ['sometimes', 'boolean'],
        ]);
        $download = (bool) ($data['download'] ?? false) || ($data['for'] ?? null) === 'download';
        $lab = LabSettings::get('print.default_format');
        $pref = $request->user() ? $this->prefs->get($request->user())['print_format'] : null;
        $format = $data['format'] ?? (in_array($pref, InvoiceLayout::FORMATS, true) ? $pref : (in_array($lab, InvoiceLayout::FORMATS, true) ? $lab : $fallback));

        $mode = $data['colour_mode'] ?? (($data['for'] ?? null) === 'print' && ! $download && in_array(LabSettings::get('print.colour_mode', 'colour'), InvoiceLayout::COLOUR_MODES, true) ? LabSettings::get('print.colour_mode', 'colour') : 'colour');

        return [$format, $mode === 'mono', $download, $data['orientation'] ?? (LabSettings::get('print.orientation') === 'landscape' ? 'landscape' : 'portrait')];
    }

    /** The printable data with the chosen paper turn (a receipt carries its invoice data one level deeper). @param array<string, mixed> $d @return array<string, mixed> */
    private static function turned(array $d, string $orientation): array
    {
        $d['look'] = ['orientation' => $orientation] + ($d['look'] ?? []);

        if (is_array($d['invoice'] ?? null)) {
            $d['invoice']['look'] = ['orientation' => $orientation] + ($d['invoice']['look'] ?? []);
        }

        return $d;
    }

    /** What the preview opens with: the person's last format, else the lab default, else the kind's fallback; plus the lab's colour default. */
    public function choices(Request $request): JsonResponse
    {
        $kind = $request->validate(['kind' => ['sometimes', 'in:invoice,receipt']])['kind'] ?? 'invoice';
        $request->query->set('for', 'print');
        [$format, $mono, , $orientation] = $this->resolve($request, $kind === 'receipt' ? 'thermal' : 'a4');

        return response()->json(['format' => $format, 'colour_mode' => $mono ? 'mono' : 'colour', 'orientation' => $orientation]);
    }

    /** Lab default paper format for invoices and receipts (settings.update). */
    public function setDefaultFormat(Request $request, CurrentTenant $tenant): JsonResponse
    {
        $d = $request->validate(['format' => ['required', 'string', Rule::in(InvoiceLayout::FORMATS)]]);
        $old = LabSettings::get('print.default_format');
        Setting::put('print', 'print.default_format', $d['format']);
        $this->audit->custom((string) $tenant->companyId(), null, 'print_default_format_changed', 'settings', (string) $tenant->companyId(), ['format' => $old], ['format' => $d['format']]);

        return response()->json(['data' => ['format' => $d['format']]]);
    }

    public function labels(Request $request): Response
    {
        $data = $request->validate(['order_id' => ['nullable', 'uuid', 'required_without:sample_ids'], 'sample_ids' => ['nullable', 'array', 'max:50', 'required_without:order_id'], 'sample_ids.*' => ['uuid']]);
        $samples = Sample::query()->with('sampleType:id,name,code')->when(isset($data['order_id']), fn ($q) => $q->where('order_id', $data['order_id']))->when(isset($data['sample_ids']), fn ($q) => $q->whereIn('id', $data['sample_ids']))->get();
        abort_if($samples->isEmpty(), 404);
        // manual numbering: a tube still waiting for its scanned barcode has nothing to print yet
        abort_if($samples->contains(fn ($s) => SampleNumbering::isPlaceholder($s->barcode)), 422, 'Scan or type the tube barcode (at collection) before printing its label.');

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
