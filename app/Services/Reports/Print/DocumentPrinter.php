<?php

namespace App\Services\Reports\Print;

use App\Services\Reports\Pdf\PdfFactory;
use App\Services\Reports\Pdf\Text;
use App\Support\Fonts\UrduFonts;
use App\Support\Qr\QrRenderer;
use Mpdf\Output\Destination;

/**
 * Non-report prints: 80 mm thermal receipt, A4 invoice, small sample barcode label(s). Pure renderers: they take plain arrays
 * (see PrintDataBuilder for the database side) so they can be tested and previewed without any records.
 */
class DocumentPrinter
{
    public function __construct(private readonly PdfFactory $factory, private readonly ?QrRenderer $qr = null) {}

    private function layout(): InvoiceLayout
    {
        return new InvoiceLayout($this->factory, $this->qr);
    }

    /**
     * Receipt. Thermal 80 mm by default (the cashier roll); a5 / a4 print the same receipt on paper.
     * Accepts the flat legacy shape (lab, receipt_no, patient name, items[{name, amount}]) or PrintDataBuilder::receipt() (with the full invoice data inside `invoice`).
     *
     * @param  array<string, mixed>  $d
     * @return array{pdf: string, pages: int, height_mm?: float}
     */
    public function receipt(array $d, string $format = 'thermal', bool $mono = false): array
    {
        $base = is_array($d['invoice'] ?? null) ? $d['invoice'] : [
            'lab' => $d['lab'] ?? [], 'patient' => is_array($d['patient'] ?? null) ? $d['patient'] : ['name' => (string) ($d['patient'] ?? '')], 'order_no' => $d['order_no'] ?? null,
            'items' => array_map(fn ($i) => ['description' => $i['name'] ?? '', 'qty' => 1, 'unit_price' => $i['amount'] ?? 0, 'total' => $i['amount'] ?? 0], $d['items'] ?? []),
            'subtotal' => $d['subtotal'] ?? 0, 'discount' => $d['discount'] ?? 0, 'tax' => 0, 'total' => $d['total'] ?? 0, 'portal' => $d['portal'] ?? null,
        ];

        $merged = array_replace($base, [
            'invoice_no' => $d['receipt_no'] ?? $base['invoice_no'] ?? '', 'paid' => $d['paid'] ?? 0, 'balance' => $d['balance'] ?? 0, 'method' => $d['method'] ?? null, 'cashier' => $d['cashier'] ?? '',
            'methods' => ! empty($d['method']) ? [ucfirst((string) $d['method'])] : ($base['methods'] ?? []), 'order_no' => $d['order_no'] ?? $base['order_no'] ?? null,
        ]);

        if (! empty($d['date'])) {
            [$merged['date'], $merged['time']] = array_pad(explode(' ', (string) $d['date'], 2), 2, '');
        }

        return $this->layout()->render($merged, $format, $mono, 'RECEIPT');
    }

    /**
     * @param  array<string, mixed>  $d  see PrintDataBuilder::invoice()
     * @return array{pdf: string, pages: int, height_mm?: float}
     */
    public function invoice(array $d, string $format = 'a4', bool $mono = false): array
    {
        return $this->layout()->render($d, $format, $mono, 'INVOICE');
    }

    /**
     * One label per sample, 50 x 25 mm, Code 128 of the sample barcode.
     *
     * @param  list<array{barcode: string, patient: string, order_no: string, sample_type: string, collected?: string, mrn?: string}>  $labels
     * @return array{pdf: string, pages: int}
     */
    public function labels(array $labels): array
    {
        $mpdf = $this->factory->make(['format' => [50, 25], 'margin_left' => 2, 'margin_right' => 2, 'margin_top' => 1.5, 'margin_bottom' => 1.5, 'default_font_size' => 6.5]);

        foreach (array_values($labels) as $n => $l) {
            if ($n > 0) {
                $mpdf->AddPage();
            }

            $code = preg_replace('/[^\x20-\x7E]/', '', (string) $l['barcode']);
            $mpdf->WriteHTML('<style>'.UrduFonts::pdfCss().' .ur{font-size:1.15em;line-height:1.5;}</style><div style="font-size:7pt;"><b>'.Text::e(mb_strimwidth((string) $l['patient'], 0, 26, '…')).'</b>'.(isset($l['mrn']) ? ' &nbsp;'.Text::e($l['mrn']) : '').'<br>'
                .Text::e($l['order_no']).' &nbsp; <b>'.Text::e($l['sample_type']).'</b>'.(isset($l['collected']) ? ' &nbsp;'.Text::e($l['collected']) : '').'</div>'
                .'<div style="text-align:center;"><barcode code="'.htmlspecialchars($code).'" type="C128B" size="0.6" height="0.55" /><br><span style="font-size:6pt;">'.Text::e($code).'</span></div>');
        }

        return ['pdf' => $mpdf->Output('', Destination::STRING_RETURN), 'pages' => $mpdf->page];
    }
}
