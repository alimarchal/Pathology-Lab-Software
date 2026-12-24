<?php

namespace App\Services\Reports\Print;

use App\Services\Reports\Pdf\PdfFactory;
use App\Services\Reports\Pdf\Text;
use App\Support\Fonts\UrduFonts;
use App\Support\Qr\QrRenderer;
use Mpdf\Output\Destination;

/**
 * A4 courier manifest of a branch-to-branch sample transfer: who sends, who receives, one row per tube (Code 128 barcode, tube type,
 * patient INITIALS + MRN only, order no), and signature lines for sender, courier and receiver. A QR of the manifest number sits top right.
 * Pure renderer over plain arrays (see SampleTransferController::manifestData).
 */
class TransferManifestPrinter
{
    public function __construct(private readonly PdfFactory $factory, private readonly QrRenderer $qr) {}

    private function qrCell(string $text): string
    {
        $qr = $this->qr->make('MANIFEST '.$text);

        return '<img src="'.$qr->dataUri().'" style="width:'.round(min($qr->sizeMm, 24), 2).'mm;height:'.round(min($qr->sizeMm, 24), 2).'mm" />';
    }

    /**
     * @param  array<string, mixed>  $d  company, manifest_no, status, from{name,code,address,phone}, to{name,code,address,phone}, courier, temperature_note, reason, created_at, dispatched_at, prepared_by, generated_by, items[{barcode, sample_type, initials, mrn, order_no, tests, status}]
     * @return array{pdf: string, pages: int}
     */
    public function render(array $d): array
    {
        $accent = '#0B5FA5';
        $mpdf = $this->factory->make(['margin_top' => 14, 'margin_bottom' => 18, 'margin_left' => 12, 'margin_right' => 12, 'margin_footer' => 6]);
        $mpdf->SetHTMLFooter('<table width="100%" style="font-size:7.5pt;color:#555;border-top:0.2mm solid #bbb;"><tr><td style="border:0;">'.Text::e($d['company'] ?? '').' - sample transfer manifest '.Text::e($d['manifest_no'] ?? '').' - patient initials only</td><td align="right" style="border:0;">Page {PAGENO} of {nbpg}</td></tr></table>');

        $party = fn (string $label, array $b) => '<td width="50%" style="border:0.2mm solid #bbb;padding:2.5mm;vertical-align:top;"><span style="font-size:7.5pt;color:#555;">'.$label.'</span><br><b style="font-size:12pt;">'.Text::e($b['name'] ?? '').'</b> <span style="color:#555;">('.Text::e($b['code'] ?? '').')</span><br>'
            .'<span style="font-size:8.5pt;">'.Text::e($b['address'] ?? '').'<br>'.Text::e($b['phone'] ?? '').'</span></td>';

        $h = '<style>body{font-size:9pt;} th{background:#e8f1f9;border-bottom:0.4mm solid '.$accent.';padding:1.5mm;text-align:left;font-size:8.5pt;} td{padding:1.4mm;border-bottom:0.15mm solid #ccc;vertical-align:middle;} tr{page-break-inside:avoid;}'.UrduFonts::pdfCss().'</style>'
            .'<table width="100%"><tr><td style="border:0;"><b style="font-size:16pt;color:'.$accent.';">SAMPLE TRANSFER MANIFEST</b><br><span style="font-size:11pt;">No: <b>'.Text::e($d['manifest_no'] ?? '').'</b></span> &nbsp; <span style="font-size:8.5pt;">Status: <b>'.Text::e(strtoupper(str_replace('_', ' ', (string) ($d['status'] ?? '')))).'</b></span><br>'
            .'<span style="font-size:8.5pt;color:#444;">Prepared '.Text::e($d['created_at'] ?? '').' by '.Text::e($d['prepared_by'] ?? '').(! empty($d['dispatched_at']) ? ' - sent '.Text::e($d['dispatched_at']) : '').'</span></td>'
            .'<td width="28mm" align="right" style="border:0;">'.$this->qrCell((string) ($d['manifest_no'] ?? '')).'</td></tr></table><br>'
            .'<table width="100%" style="border-collapse:separate;border-spacing:0;"><tr>'.$party('FROM (sending branch)', $d['from'] ?? []).'<td width="4mm" style="border:0;"></td>'.$party('TO (processing branch)', $d['to'] ?? []).'</tr></table><br>'
            .'<table width="100%" style="font-size:8.5pt;"><tr><td style="border:0;">Courier / carrier: <b>'.Text::e($d['courier'] ?? '-').'</b></td><td style="border:0;">Transport condition: <b>'.Text::e($d['temperature_note'] ?? '-').'</b></td><td style="border:0;">Reason: <b>'.Text::e($d['reason'] ?? '-').'</b></td><td style="border:0;" align="right">Tubes: <b>'.count($d['items'] ?? []).'</b></td></tr></table><br>'
            .'<table width="100%" style="border-collapse:collapse;"><thead><tr><th width="8mm">#</th><th width="52mm">Barcode</th><th>Tube</th><th>Patient</th><th>Order</th><th>Tests</th><th width="12mm">Rcvd</th></tr></thead><tbody>';

        foreach (array_values($d['items'] ?? []) as $n => $i) {
            $code = preg_replace('/[^\x20-\x7E]/', '', (string) $i['barcode']);
            $h .= '<tr><td>'.($n + 1).'</td><td><barcode code="'.htmlspecialchars($code).'" type="C128B" size="0.6" height="0.45" /><br><span style="font-size:7.5pt;line-height:1.7;">'.Text::e($code).'</span></td>'
                .'<td>'.Text::e($i['sample_type'] ?? '').'</td><td><b>'.Text::e($i['initials'] ?? '').'</b><br><span style="font-size:8pt;">'.Text::e($i['mrn'] ?? '').'</span></td><td>'.Text::e($i['order_no'] ?? '').'</td>'
                .'<td style="font-size:8pt;">'.Text::e($i['tests'] ?? '').'</td><td align="center"><span style="font-size:14pt;">&#9744;</span></td></tr>';
        }

        $line = fn (string $who) => '<td width="33%" style="border:0;padding:14mm 4mm 0 0;"><table width="100%" style="border-collapse:collapse;"><tr><td style="border:0;border-top:0.3mm solid #000;padding:1mm 0 0 0;font-size:8pt;">'.$who.'<br>Name / signature / date-time</td></tr></table></td>';
        $h .= '</tbody></table><br><br><table width="100%"><tr>'.$line('Sent by (sending branch)').$line('Courier').$line('Received by (processing branch)').'</tr></table>'
            .'<div style="font-size:7.5pt;color:#555;margin-top:4mm;">Check every tube against this list on arrival; write any difference or damage next to the tube. Printed by '.Text::e($d['generated_by'] ?? '').'.</div>';

        $mpdf->WriteHTML($h);

        return ['pdf' => $mpdf->Output('', Destination::STRING_RETURN), 'pages' => $mpdf->page];
    }
}
