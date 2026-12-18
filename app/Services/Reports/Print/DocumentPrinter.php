<?php

namespace App\Services\Reports\Print;

use App\Services\Reports\Pdf\PdfFactory;
use App\Services\Reports\Pdf\Text;
use App\Support\Fonts\UrduFonts;
use Mpdf\Output\Destination;

/**
 * Non-report prints: 80 mm thermal receipt, A4 invoice, small sample barcode label(s). Pure renderers: they take plain arrays
 * (see PrintDataBuilder for the database side) so they can be tested and previewed without any records.
 */
class DocumentPrinter
{
    public function __construct(private readonly PdfFactory $factory) {}

    private static function money(mixed $v): string
    {
        return number_format((float) $v, 2);
    }

    /**
     * @param  array<string, mixed>  $d  lab{name,address,phone}, receipt_no, date, patient, order_no, items[{name, amount}], subtotal, discount, total, paid, balance, method, cashier
     * @return array{pdf: string, pages: int, height_mm: float}
     */
    public function receipt(array $d): array
    {
        $body = '<style>body{font-size:8.5pt;} td{padding:0.4mm 0;vertical-align:top;} .c{text-align:center;} .r{text-align:right;} hr{border:0;border-top:0.2mm dashed #000;}'.UrduFonts::pdfCss().'</style>'
            .'<div class="c"><b style="font-size:11pt;">'.Text::e($d['lab']['name'] ?? '').'</b><br>'.Text::e($d['lab']['address'] ?? '').'<br>'.Text::e($d['lab']['phone'] ?? '').'</div><hr>'
            .'<table width="100%"><tr><td>Receipt</td><td class="r"><b>'.Text::e($d['receipt_no'] ?? '').'</b></td></tr><tr><td>Date</td><td class="r">'.Text::e($d['date'] ?? '').'</td></tr>'
            .'<tr><td>Order</td><td class="r">'.Text::e($d['order_no'] ?? '').'</td></tr><tr><td>Patient</td><td class="r">'.Text::e($d['patient'] ?? '').'</td></tr></table><hr>'
            .'<table width="100%">';

        foreach ($d['items'] ?? [] as $i) {
            $body .= '<tr><td>'.Text::e($i['name']).'</td><td class="r" width="22mm">'.self::money($i['amount']).'</td></tr>';
        }

        $body .= '</table><hr><table width="100%"><tr><td>Subtotal</td><td class="r">'.self::money($d['subtotal'] ?? 0).'</td></tr>'
            .(($d['discount'] ?? 0) > 0 ? '<tr><td>Discount</td><td class="r">-'.self::money($d['discount']).'</td></tr>' : '')
            .'<tr><td><b>Total</b></td><td class="r"><b>'.self::money($d['total'] ?? 0).'</b></td></tr>'
            .'<tr><td>Paid'.(isset($d['method']) ? ' ('.Text::e($d['method']).')' : '').'</td><td class="r">'.self::money($d['paid'] ?? 0).'</td></tr>'
            .'<tr><td><b>Balance</b></td><td class="r"><b>'.self::money($d['balance'] ?? 0).'</b></td></tr></table><hr>'
            .'<div class="c" style="font-size:7.5pt;">Cashier: '.Text::e($d['cashier'] ?? '').'<br>Thank you. Please keep this receipt to collect your reports.</div>';

        $make = fn (float $h) => $this->factory->make(['format' => [80, $h], 'margin_left' => 4, 'margin_right' => 4, 'margin_top' => 4, 'margin_bottom' => 4, 'default_font_size' => 8.5]);

        // pass 1 on a tall page to measure, pass 2 on the exact height so the roll is not wasted
        $probe = $make(1000);
        $probe->WriteHTML($body);
        $height = max(60.0, round($probe->y + 6, 1));

        $mpdf = $make($height);
        $mpdf->WriteHTML($body);

        return ['pdf' => $mpdf->Output('', Destination::STRING_RETURN), 'pages' => $mpdf->page, 'height_mm' => $height];
    }

    /**
     * @param  array<string, mixed>  $d  lab{name,address,phone,tax_no}, invoice_no, date, due_date, status, patient{name,mrn,phone}, items[{description, qty, unit_price, discount, total}], subtotal, discount, tax, total, paid, balance, notes, accent
     * @return array{pdf: string, pages: int}
     */
    public function invoice(array $d): array
    {
        $accent = Text::colour($d['accent'] ?? null);
        $mpdf = $this->factory->make(['margin_top' => 18, 'margin_bottom' => 16, 'margin_header' => 8, 'margin_footer' => 6]);
        $mpdf->SetHTMLFooter('<table width="100%" style="font-size:7.5pt;color:#555;border-top:0.2mm solid #bbb;"><tr><td>'.Text::e($d['lab']['name'] ?? '').' - computer generated invoice</td><td align="right">Page {PAGENO} of {nbpg}</td></tr></table>');

        $h = '<style>body{font-size:9.5pt;} th{background:'.Text::tint($accent, 0.12).';border-bottom:0.4mm solid '.$accent.';padding:1.5mm;text-align:left;} td{padding:1.4mm;border-bottom:0.15mm solid #ccc;vertical-align:top;} tr{page-break-inside:avoid;} .r{text-align:right;}'.UrduFonts::pdfCss().'</style>'
            .'<table width="100%"><tr><td><b style="font-size:15pt;color:'.$accent.';">'.Text::e($d['lab']['name'] ?? '').'</b><br>'.Text::nl2br($d['lab']['address'] ?? '').'<br>'.Text::e($d['lab']['phone'] ?? '').(isset($d['lab']['tax_no']) ? '<br>Tax no: '.Text::e($d['lab']['tax_no']) : '').'</td>'
            .'<td class="r"><b style="font-size:16pt;">INVOICE</b><br>No: <b>'.Text::e($d['invoice_no'] ?? '').'</b><br>Date: '.Text::e($d['date'] ?? '').(isset($d['due_date']) ? '<br>Due: '.Text::e($d['due_date']) : '').'<br>Status: '.Text::e(strtoupper((string) ($d['status'] ?? ''))).'</td></tr></table><br>'
            .'<table width="100%" style="border:0.2mm solid #bbb;"><tr><td style="border:0;"><b>Bill to</b><br>'.Text::e($d['patient']['name'] ?? '').'<br>MRN: '.Text::e($d['patient']['mrn'] ?? '').' &nbsp; '.Text::e($d['patient']['phone'] ?? '').'</td></tr></table><br>'
            .'<table width="100%" style="border-collapse:collapse;"><thead><tr><th>#</th><th>Description</th><th class="r">Qty</th><th class="r">Unit price</th><th class="r">Discount</th><th class="r">Amount</th></tr></thead><tbody>';

        foreach (array_values($d['items'] ?? []) as $n => $i) {
            $h .= '<tr><td>'.($n + 1).'</td><td>'.Text::e($i['description']).'</td><td class="r">'.(float) $i['qty'].'</td><td class="r">'.self::money($i['unit_price']).'</td><td class="r">'.self::money($i['discount'] ?? 0).'</td><td class="r">'.self::money($i['total']).'</td></tr>';
        }

        $row = fn (string $l, string $v, bool $b = false) => '<tr><td style="border:0;">'.($b ? '<b>'.$l.'</b>' : $l).'</td><td class="r" style="border:0;">'.($b ? '<b>'.$v.'</b>' : $v).'</td></tr>';
        $h .= '</tbody></table><br><table width="50%" align="right" style="border-collapse:collapse;">'.$row('Subtotal', self::money($d['subtotal'] ?? 0))
            .$row('Discount', '-'.self::money($d['discount'] ?? 0)).$row('Tax', self::money($d['tax'] ?? 0)).$row('Total', self::money($d['total'] ?? 0), true)
            .$row('Paid', self::money($d['paid'] ?? 0)).$row('Balance due', self::money($d['balance'] ?? 0), true).'</table>'
            .(($d['notes'] ?? '') !== '' ? '<br style="clear:both;"><div style="font-size:8.5pt;color:#444;"><b>Notes:</b> '.Text::nl2br($d['notes']).'</div>' : '');

        $mpdf->WriteHTML($h);

        return ['pdf' => $mpdf->Output('', Destination::STRING_RETURN), 'pages' => $mpdf->page];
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
