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
     * Code 128 with runs of digits packed two by two (set C), the rest in set B: the same number in fewer, wider bars.
     *
     * @return array{0: string, 1: int} the codes for mPDF's C128RAW (start first; it adds check and stop) and the width in modules
     */
    private static function code128(string $text): array
    {
        $codes = [];
        $set = '';

        foreach (preg_split('/((?:\d\d){2,})(?!\d)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $c = preg_match('/^(?:\d\d){2,}$/', $part) === 1;
            $want = $c ? 'C' : 'B';

            if ($set !== $want) {
                $codes[] = $set === '' ? ($c ? 105 : 104) : ($c ? 99 : 100);
                $set = $want;
            }

            array_push($codes, ...($c ? array_map(intval(...), str_split($part, 2)) : array_map(fn (string $ch) => ord($ch) - 32, str_split($part))));
        }

        return [implode(' ', $codes), (count($codes) + 1) * 11 + 13];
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
            $cut = fn (mixed $v, int $n) => Text::e(mb_strimwidth((string) $v, 0, $n, '…'));
            [$name, $mrn, $order, $type, $at] = [(string) $l['patient'], (string) ($l['mrn'] ?? ''), (string) $l['order_no'], (string) $l['sample_type'], (string) ($l['collected'] ?? '')];

            // two lines when everything fits; a long name or tube type gets a third line instead of pushing the barcode off the label
            $three = mb_strlen($name) + mb_strlen($mrn) > 31 || mb_strlen($order.$type.$at) > 31;
            $text = $three
                ? '<b>'.$cut($name, 27).'</b><br>'.$cut($mrn, 14).' &nbsp;<b>'.$cut($type, 17).'</b><br>'.$cut($order, 20).' &nbsp;'.$cut($at, 14)
                : '<b>'.Text::e($name).'</b>'.($mrn !== '' ? ' &nbsp;'.Text::e($mrn) : '').'<br>'.Text::e($order).' &nbsp; <b>'.Text::e($type).'</b>'.($at !== '' ? ' &nbsp;'.Text::e($at) : '');

            // Bars of 0.25 mm (two dots of a 203 dpi label printer) when they fit; a very long number gets thinner bars but keeps its quiet zone.
            [$codes, $modules] = self::code128($code);
            $size = round(min(0.25, 45 / $modules) / 0.381, 3);
            $mpdf->SetAutoPageBreak(false); // one tube, one label
            $mpdf->WriteHTML('<style>'.UrduFonts::pdfCss().' .ur{font-size:1.15em;line-height:1.3;}</style><div style="font-size:7pt;line-height:1.2;">'.$text.'</div>'
                .'<div style="text-align:center;margin-top:0.6mm;"><barcode code="'.$codes.'" type="C128RAW" size="'.$size.'" height="'.round(($three ? 0.95 : 1.2) * 0.6 / $size, 2).'" /><br><span style="font-size:6.5pt;">'.Text::e($code).'</span></div>');
        }

        return ['pdf' => $mpdf->Output('', Destination::STRING_RETURN), 'pages' => $mpdf->page];
    }
}
