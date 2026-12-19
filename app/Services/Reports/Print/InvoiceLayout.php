<?php

namespace App\Services\Reports\Print;

use App\Services\Reports\Pdf\PdfFactory;
use App\Services\Reports\Pdf\Text;
use App\Support\Fonts\UrduFonts;
use App\Support\Qr\QrRenderer;
use Mpdf\Output\Destination;

/**
 * The printed invoice / receipt in three paper formats, in colour or pure black and white:
 *   thermal  80 mm roll (height measured, no wasted paper)
 *   a5       148 x 210 mm portrait, the paper-saving default for 3-8 line invoices
 *   a4       210 x 297 mm
 * A long list continues on the next page(s) with a slim repeated header and a repeated column header. mPDF has no flexbox, so the
 * design is built from tables: one accent colour, light tints (dropped in mono), hierarchy by weight, rules and borders.
 */
class InvoiceLayout
{
    public const FORMATS = ['thermal', 'a5', 'a4'];

    public const COLOUR_MODES = ['colour', 'mono'];

    public function __construct(private readonly PdfFactory $factory, private readonly ?QrRenderer $qr = null) {}

    /**
     * @param  array<string, mixed>  $d  see PrintDataBuilder::invoice() (every key optional)
     * @return array{pdf: string, pages: int, height_mm?: float}
     */
    public function render(array $d, string $format = 'a4', bool $mono = false, string $title = 'INVOICE'): array
    {
        $format = in_array($format, self::FORMATS, true) ? $format : 'a4';
        $p = $this->palette($d, $mono);

        return $format === 'thermal' ? $this->thermal($d, $p, $title) : $this->paged($d, $p, $format, $title);
    }

    /** @return array<string, mixed> */
    private function palette(array $d, bool $mono): array
    {
        $accent = $mono ? '#000000' : Text::colour($d['look']['accent'] ?? $d['accent'] ?? null);

        return [
            'mono' => $mono, 'accent' => $accent, 'tint' => $mono ? '#FFFFFF' : Text::tint($accent, 0.09), 'tint2' => $mono ? '#FFFFFF' : Text::tint($accent, 0.2),
            'ink' => '#111111', 'mute' => $mono ? '#222222' : '#5A6270', 'line' => $mono ? '#444444' : '#C9CED6',
            'urdu' => (string) ($d['look']['urdu_css'] ?? UrduFonts::pdfCss()), 'logo' => $d['look']['logo'] ?? null,
            'name' => (string) (($d['look']['name'] ?? '') ?: ($d['lab']['name'] ?? '')),
        ];
    }

    private static function money(mixed $v): string
    {
        return number_format((float) $v, 2);
    }

    private static function qty(mixed $v): string
    {
        $f = (float) $v;

        return $f == floor($f) ? (string) (int) $f : rtrim(rtrim(number_format($f, 2), '0'), '.');
    }

    /** @return array{0: string, 1: string} PAID|PARTIAL|DUE|VOID and its colour */
    private function status(array $d, array $p): array
    {
        $total = (float) ($d['total'] ?? 0);
        $paid = (float) ($d['paid'] ?? 0);
        $balance = (float) ($d['balance'] ?? max(0, $total - $paid));
        $raw = strtolower((string) ($d['status'] ?? ''));

        [$word, $col] = match (true) {
            in_array($raw, ['void', 'cancelled', 'canceled'], true) => ['VOID', '#6B7280'],
            $total > 0 && $balance <= 0.004 => ['PAID', '#1B7F3B'],
            $paid > 0.004 => ['PARTIAL', '#B26A00'],
            default => ['DUE', '#B3261E'],
        };

        return [$word, $p['mono'] ? '#000000' : $col];
    }

    private function qrImg(?string $url, float $mm): string
    {
        if ($url === null || $url === '') {
            return '';
        }

        try {
            $qr = ($this->qr ?? new QrRenderer)->make($url);
        } catch (\InvalidArgumentException) {
            return '';
        }

        return '<img src="'.$qr->dataUri().'" style="width:'.$mm.'mm; height:'.$mm.'mm" />';
    }

    /** Patient online-access block: QR beside login ID and (while unused) the temporary password. Same wording and rules as the report's block. */
    private function portal(array $d, array $p, string $format): string
    {
        $portal = $d['portal'] ?? null;

        if (! is_array($portal) || empty($portal['url'])) {
            return '';
        }

        $big = $format === 'a4';
        $thermal = $format === 'thermal';
        $qr = $this->qrImg((string) $portal['url'], $thermal ? 24.0 : ($big ? 27.0 : 22.0));
        $fs = $thermal ? '7.5pt' : ($big ? '8.8pt' : '8pt');
        $head = '<b style="color:'.$p['accent'].';font-size:'.($thermal ? '8pt' : '9pt').';">Online access to your reports</b>';
        $text = 'Portal: <b>'.Text::e($portal['url']).'</b><br>Login ID: <b>'.Text::e($portal['login'] ?? '').'</b><br>'
            .match ($portal['state'] ?? '') {
                'temp' => 'Temporary password: <b style="font-size:'.($thermal ? '9pt' : '10pt').';">'.Text::e($portal['password'] ?? '').'</b><br><span style="font-size:'.($thermal ? '6.5pt' : '7pt').';color:'.$p['mute'].';">First sign-in asks for your date of birth (or the last 4 digits of your phone) and a new password.'.(! empty($portal['expires_at']) ? ' Valid until '.Text::e($portal['expires_at']).'.' : '').'</span>',
                'own' => 'Use your own password. If you forgot it, ask at the counter to reset it.',
                default => 'Your temporary password has expired. Ask at the counter for a new one.',
            };
        $box = 'border:0.3mm solid '.($p['mono'] ? '#000' : $p['accent']).';background:'.$p['tint'].';';

        if ($thermal) {
            return '<table width="100%" style="'.$box.'margin-top:2mm;page-break-inside:avoid;"><tr><td style="text-align:center;padding:1.5mm 1mm 0 1mm;">'.$qr.'</td></tr><tr><td style="font-size:'.$fs.';padding:1mm 1.5mm 1.5mm 1.5mm;text-align:center;">'.$head.'<br>'.$text.'</td></tr></table>';
        }

        return '<table width="100%" style="'.$box.'page-break-inside:avoid;"><tr><td colspan="2" style="padding:1.5mm 2mm 0 2mm;">'.$head.'</td></tr><tr><td style="width:'.($big ? 31 : 25).'mm;text-align:center;vertical-align:middle;padding:1mm 1.5mm 1.5mm 1.5mm;">'.$qr.'</td><td style="font-size:'.$fs.';padding:0.5mm 2mm 1.5mm 0;vertical-align:middle;">'.$text.'</td></tr></table>';
    }

    private function css(array $p, string $format): string
    {
        $fs = ['thermal' => '8pt', 'a5' => '8.3pt', 'a4' => '9.5pt'][$format];
        $pad = ['thermal' => '0.5mm', 'a5' => '1.15mm', 'a4' => '1.7mm'][$format];

        return '<style>body{font-size:'.$fs.';color:'.$p['ink'].';} td,th{vertical-align:top;} .r{text-align:right;} .c{text-align:center;} .mute{color:'.$p['mute'].';}'
            .' table.items{border-collapse:collapse;} table.items th{background:'.$p['tint2'].';color:'.$p['ink'].';font-size:'.($format === 'a4' ? '8.3pt' : '7.3pt').';text-transform:uppercase;padding:'.$pad.' 1.4mm;text-align:left;border-top:0.4mm solid '.$p['accent'].';border-bottom:0.4mm solid '.$p['accent'].';}'
            .' table.items th.r,table.items td.r{text-align:right;} table.items td{padding:'.$pad.' 1.4mm;border-bottom:0.15mm solid '.$p['line'].';} table.items tr{page-break-inside:avoid;} .code{font-size:0.82em;color:'.$p['mute'].';}'
            .' .lbl{font-size:0.82em;color:'.$p['mute'].';text-transform:uppercase;letter-spacing:0.2mm;} hr{border:0;border-top:0.2mm dashed #000;}'.$p['urdu'].'</style>';
    }

    /** Lab letterhead: logo + name + address lines on the left, document title and numbers on the right. */
    private function head(array $d, array $p, string $format, string $title): string
    {
        $lab = $d['lab'] ?? [];
        $big = $format === 'a4';
        $logoH = $big ? 15 : 11;
        $logo = $p['logo'] ? '<img src="'.$p['logo'].'" style="height:'.$logoH.'mm;" />' : '';
        $lines = array_filter([Text::nl2br($lab['address'] ?? ''), trim(implode('  |  ', array_filter([$lab['phone'] ?? '', $lab['email'] ?? '']))) !== '' ? Text::e(implode('  |  ', array_filter([$lab['phone'] ?? '', $lab['email'] ?? '']))) : '', ! empty($lab['tax_no']) ? 'Tax no: '.Text::e($lab['tax_no']) : '']);
        $name = '<b style="font-size:'.($big ? '16pt' : '13pt').';color:'.$p['accent'].';">'.Text::e($p['name']).'</b>';
        $tag = ! empty($d['look']['tagline']) ? '<br><span class="mute" style="font-size:0.9em;">'.Text::e($d['look']['tagline']).'</span>' : '';
        $left = '<table><tr>'.($logo !== '' ? '<td style="padding-right:2.5mm;vertical-align:middle;">'.$logo.'</td>' : '').'<td style="vertical-align:middle;">'.$name.$tag.'<br><span class="mute" style="font-size:'.($big ? '8.5pt' : '7.5pt').';line-height:1.35;">'.implode('<br>', $lines).'</span></td></tr></table>';
        $right = '<div style="font-size:'.($big ? '21pt' : '16pt').';font-weight:bold;letter-spacing:0.4mm;color:'.$p['accent'].';">'.Text::e($title).'</div>'
            .'<div style="font-size:'.($big ? '10pt' : '8.5pt').';"># <b>'.Text::e($d['invoice_no'] ?? '').'</b></div>'
            .'<div class="mute" style="font-size:'.($big ? '9pt' : '7.8pt').';">'.Text::e(trim(($d['date'] ?? '').'  '.($d['time'] ?? ''))).'</div>';

        return '<table width="100%"><tr><td style="width:62%;">'.$left.'</td><td class="r" style="width:38%;">'.$right.'</td></tr></table>'
            .'<div style="border-top:0.7mm solid '.$p['accent'].';margin-top:1.5mm;font-size:1pt;line-height:1pt;">&nbsp;</div>';
    }

    /** Slim header for pages 2+ (repeated). */
    private function contHeader(array $d, array $p, string $title): string
    {
        return '<table width="100%" style="border-bottom:0.5mm solid '.$p['accent'].';font-size:8.5pt;"><tr><td><b style="color:'.$p['accent'].';">'.Text::e($p['name']).'</b></td>'
            .'<td class="r"><b>'.Text::e($title).' '.Text::e($d['invoice_no'] ?? '').'</b> &nbsp;<span class="mute">'.Text::e($d['patient']['name'] ?? '').' &middot; '.Text::e($d['date'] ?? '').' &middot; continued</span></td></tr></table>';
    }

    private function info(array $d, array $p, string $format): string
    {
        $pt = $d['patient'] ?? [];
        $ageSex = trim(implode(' / ', array_filter([$pt['age'] ?? '', $pt['sex'] ?? ''])));
        $cell = fn (string $label, string $val) => '<span class="lbl">'.$label.'</span><br><b>'.($val === '' ? '-' : $val).'</b>';
        $bg = 'background:'.$p['tint'].';border:0.2mm solid '.$p['line'].';padding:1.8mm 2.2mm;';
        $small = $format !== 'a4';

        $left = '<b style="font-size:'.($small ? '10pt' : '11.5pt').';">'.Text::e($pt['name'] ?? '').'</b><br><span class="mute">'.(str_starts_with(strtoupper((string) ($pt['mrn'] ?? '')), 'MRN') ? '' : 'MRN ').Text::e($pt['mrn'] ?? '-').($ageSex !== '' ? ' &middot; '.Text::e($ageSex) : '').(! empty($pt['phone']) ? ' &middot; '.Text::e($pt['phone']) : '').'</span>';
        $right = '<table width="100%"><tr><td>'.$cell('Order', Text::e($d['order_no'] ?? '')).'</td><td>'.$cell('Referred by', Text::e($d['referrer'] ?? '')).'</td>'
            .(! empty($d['ready_at']) ? '<td>'.$cell('Report ready', Text::e($d['ready_at'])).'</td>' : '').'</tr></table>';

        return '<table width="100%" style="margin-top:2.5mm;" cellspacing="0"><tr><td style="width:44%;'.$bg.'"><span class="lbl">Patient</span><br>'.$left.'</td><td style="width:2mm;"></td><td style="'.$bg.'vertical-align:middle;">'.$right.'</td></tr></table>';
    }

    private function itemsTable(array $d, array $p, string $format): string
    {
        $items = array_values($d['items'] ?? []);
        $anyDisc = (bool) array_filter($items, fn ($i) => (float) ($i['discount'] ?? 0) > 0);
        $h = '<table class="items" width="100%" style="margin-top:3mm;"><thead><tr><th style="width:6mm;">#</th><th>Test / service</th><th class="r" style="width:9mm;">Qty</th><th class="r" style="width:'.($format === 'a4' ? '22' : '17').'mm;">Rate</th>'
            .($anyDisc ? '<th class="r" style="width:'.($format === 'a4' ? '20' : '15').'mm;">Disc.</th>' : '').'<th class="r" style="width:'.($format === 'a4' ? '25' : '19').'mm;">Amount</th></tr></thead><tbody>';

        foreach ($items as $n => $i) {
            $code = ! empty($i['code']) ? ' <span class="code">'.Text::e($i['code']).'</span>' : '';
            $h .= '<tr><td class="mute">'.($n + 1).'</td><td>'.Text::e($i['description'] ?? $i['name'] ?? '').$code.'</td><td class="r">'.self::qty($i['qty'] ?? 1).'</td><td class="r">'.self::money($i['unit_price'] ?? $i['total'] ?? 0).'</td>'
                .($anyDisc ? '<td class="r">'.((float) ($i['discount'] ?? 0) > 0 ? '-'.self::money($i['discount']) : '').'</td>' : '').'<td class="r"><b>'.self::money($i['total'] ?? 0).'</b></td></tr>';
        }

        return $h.'</tbody></table>';
    }

    private function totals(array $d, array $p, string $format): string
    {
        [$word, $col] = $this->status($d, $p);
        $row = fn (string $l, string $v, bool $b = false, string $extra = '') => '<tr><td style="padding:0.7mm 0;'.$extra.'">'.($b ? '<b>'.$l.'</b>' : $l).'</td><td class="r" style="padding:0.7mm 0;'.$extra.'">'.($b ? '<b>'.$v.'</b>' : $v).'</td></tr>';
        $t = '<table width="100%" cellspacing="0">'.$row('Subtotal', self::money($d['subtotal'] ?? 0));

        if ((float) ($d['discount'] ?? 0) > 0) {
            $t .= $row('Discount', '-'.self::money($d['discount']));
        }

        if ((float) ($d['tax'] ?? 0) > 0) {
            $t .= $row('Tax', self::money($d['tax']));
        }

        $t .= '<tr><td colspan="2" style="border-top:0.5mm solid '.$p['accent'].';font-size:1pt;line-height:1pt;">&nbsp;</td></tr>'
            .$row('Total', self::money($d['total'] ?? 0), true, 'font-size:'.($format === 'a4' ? '12pt' : '10.5pt').';')
            .$row('Paid'.(! empty($d['methods']) ? ' ('.Text::e(implode(', ', $d['methods'])).')' : ''), self::money($d['paid'] ?? 0))
            .$row('Balance due', self::money($d['balance'] ?? 0), true, 'background:'.$p['tint2'].';')
            .'</table>';

        $stamp = '<table align="center" style="margin-top:2.5mm;border:0.7mm solid '.$col.';"><tr><td style="color:'.$col.';font-size:'.($format === 'a4' ? '14pt' : '12pt').';font-weight:bold;letter-spacing:0.8mm;padding:0.8mm 5mm;">'.$word.'</td></tr></table>';

        return $t.$stamp;
    }

    private function footer(array $d, array $p, string $format, bool $pages): string
    {
        $cta = ! empty($d['look']['footer_cta']) ? Text::e($d['look']['footer_cta']) : 'Thank you for choosing '.Text::e($p['name']).'.';
        $note = ! empty($d['look']['footer_note']) ? Text::e($d['look']['footer_note']) : 'Keep this invoice to collect your reports. Fees once paid are non-refundable except as per lab policy.';

        return '<table width="100%" style="border-top:0.2mm solid '.$p['line'].';font-size:7pt;color:'.$p['mute'].';"><tr><td><b style="color:'.$p['ink'].';">'.$cta.'</b><br>'.$note.'<br>Computer generated invoice - no signature required.</td>'
            .($pages ? '<td class="r" style="vertical-align:bottom;white-space:nowrap;">Page {PAGENO} of {nbpg}</td>' : '').'</tr></table>';
    }

    /** @return array{pdf: string, pages: int} */
    private function paged(array $d, array $p, string $format, string $title): array
    {
        $a4 = $format === 'a4';
        $mpdf = $this->factory->make(['format' => $a4 ? 'A4' : 'A5', 'orientation' => 'P', 'margin_left' => $a4 ? 12 : 8, 'margin_right' => $a4 ? 12 : 8, 'margin_top' => $a4 ? 12 : 8, 'margin_bottom' => $a4 ? 24 : 21, 'margin_header' => 6, 'margin_footer' => $a4 ? 7 : 5,
            'default_font_size' => $a4 ? 9.5 : 8.3, 'urdu_font' => $d['look']['urdu_font'] ?? null]);
        $mpdf->SetHTMLFooter($this->footer($d, $p, $format, true));
        $mpdf->WriteHTML($this->css($p, $format));

        $first = $this->head($d, $p, $format, $title).$this->info($d, $p, $format);
        $mpdf->WriteHTML($first);

        // pages 2+ carry the slim header (set after page 1 is already started, so page 1 keeps its full letterhead and tight margin)
        $mpdf->SetTopMargin($a4 ? 20 : 17);
        $mpdf->SetHTMLHeader($this->contHeader($d, $p, $title));

        $mpdf->WriteHTML($this->itemsTable($d, $p, $format));

        $portal = $this->portal($d, $p, $format);
        $bottom = '<table width="100%" style="margin-top:3.5mm;page-break-inside:avoid;" cellspacing="0"><tr><td style="width:'.($portal === '' ? '1' : '54').'%;vertical-align:top;padding-right:3mm;">'.$portal
            .(($d['notes'] ?? '') !== '' ? '<div style="font-size:7.5pt;margin-top:1.5mm;" class="mute"><b>Notes:</b> '.Text::nl2br($d['notes']).'</div>' : '').'</td><td style="vertical-align:top;">'.$this->totals($d, $p, $format).'</td></tr></table>';
        $mpdf->WriteHTML($bottom);

        return ['pdf' => $mpdf->Output('', Destination::STRING_RETURN), 'pages' => $mpdf->page];
    }

    /** @return array{pdf: string, pages: int, height_mm: float} */
    private function thermal(array $d, array $p, string $title): array
    {
        $lab = $d['lab'] ?? [];
        [$word, $col] = $this->status($d, $p);
        $pt = $d['patient'] ?? [];
        $kv = fn (string $k, string $v) => $v === '' ? '' : '<tr><td class="mute">'.$k.'</td><td class="r">'.$v.'</td></tr>';
        $logo = $p['logo'] ? '<img src="'.$p['logo'].'" style="height:10mm;" /><br>' : '';
        $sep = '<div style="border-top:0.25mm dashed #000;margin:1.5mm 0;font-size:1pt;line-height:1pt;">&nbsp;</div>';

        $body = $this->css($p, 'thermal')
            .'<div class="c">'.$logo.'<b style="font-size:11.5pt;color:'.$p['accent'].';">'.Text::e($p['name']).'</b><br><span style="font-size:7.3pt;">'.Text::nl2br($lab['address'] ?? '').(! empty($lab['phone']) ? '<br>'.Text::e($lab['phone']) : '').(! empty($lab['tax_no']) ? '<br>Tax no: '.Text::e($lab['tax_no']) : '').'</span></div>'
            .'<div class="c" style="margin-top:1.5mm;"><span style="border-top:0.5mm solid '.$p['accent'].';border-bottom:0.5mm solid '.$p['accent'].';font-size:10.5pt;font-weight:bold;letter-spacing:0.6mm;padding:0.3mm 3mm;">'.Text::e($title).'</span></div>'.$sep
            .'<table width="100%">'.$kv('No', '<b>'.Text::e($d['invoice_no'] ?? '').'</b>').$kv('Date', Text::e(trim(($d['date'] ?? '').' '.($d['time'] ?? '')))).$kv('Order', Text::e($d['order_no'] ?? ''))
            .$kv('Patient', '<b>'.Text::e($pt['name'] ?? '').'</b>').$kv('MRN', Text::e($pt['mrn'] ?? '')).$kv('Age / Sex', Text::e(trim(implode(' / ', array_filter([$pt['age'] ?? '', $pt['sex'] ?? '']))))).$kv('Ref. by', Text::e($d['referrer'] ?? '')).'</table>'.$sep
            .'<table width="100%" style="font-size:7.3pt;"><tr><td><b>ITEM</b></td><td class="r"><b>AMOUNT</b></td></tr></table>';

        $body .= '<table width="100%" style="margin-top:0.5mm;">';

        foreach ($d['items'] ?? [] as $i) {
            $qty = (float) ($i['qty'] ?? 1);
            $rate = (float) ($i['unit_price'] ?? $i['total'] ?? 0);
            $sub = ($qty != 1.0 || ! empty($i['code']) || (float) ($i['discount'] ?? 0) > 0)
                ? '<br><span class="mute" style="font-size:7pt;">'.trim((! empty($i['code']) ? Text::e($i['code']).'  ' : '').($qty != 1.0 ? self::qty($qty).' x '.self::money($rate) : '').((float) ($i['discount'] ?? 0) > 0 ? '  disc -'.self::money($i['discount']) : '')).'</span>' : '';
            $body .= '<tr><td style="padding:0.5mm 0;border-bottom:0.1mm dotted #777;">'.Text::e($i['description'] ?? $i['name'] ?? '').$sub.'</td><td class="r" style="width:20mm;padding:0.5mm 0;border-bottom:0.1mm dotted #777;"><b>'.self::money($i['total'] ?? 0).'</b></td></tr>';
        }

        $body .= '</table>'.$sep.'<table width="100%">'.$kv('Subtotal', self::money($d['subtotal'] ?? 0)).((float) ($d['discount'] ?? 0) > 0 ? $kv('Discount', '-'.self::money($d['discount'])) : '').((float) ($d['tax'] ?? 0) > 0 ? $kv('Tax', self::money($d['tax'])) : '')
            .'<tr><td style="font-size:10.5pt;"><b>TOTAL</b></td><td class="r" style="font-size:10.5pt;"><b>'.self::money($d['total'] ?? 0).'</b></td></tr>'
            .$kv('Paid'.(! empty($d['methods']) ? ' ('.Text::e(implode(', ', $d['methods'])).')' : (! empty($d['method']) ? ' ('.Text::e($d['method']).')' : '')), self::money($d['paid'] ?? 0))
            .'<tr><td><b>Balance</b></td><td class="r"><b>'.self::money($d['balance'] ?? 0).'</b></td></tr></table>'
            .'<table align="center" style="margin-top:1.5mm;border:0.6mm solid '.$col.';"><tr><td style="color:'.$col.';font-size:11pt;font-weight:bold;letter-spacing:0.7mm;padding:0.5mm 4mm;">'.$word.'</td></tr></table>'
            .(! empty($d['ready_at']) ? '<div class="c" style="margin-top:1.5mm;font-size:7.5pt;">Reports ready: <b>'.Text::e($d['ready_at']).'</b></div>' : '')
            .$this->portal($d, $p, 'thermal')
            .$sep.'<div class="c" style="font-size:7pt;">'.(! empty($d['cashier']) ? 'Cashier: '.Text::e($d['cashier']).'<br>' : '').'<b>Thank you for choosing '.Text::e($p['name']).'.</b><br>Keep this to collect your reports.<br>Computer generated - no signature required.</div>';

        $make = fn (float $h) => $this->factory->make(['format' => [80, $h], 'margin_left' => 3.5, 'margin_right' => 3.5, 'margin_top' => 4, 'margin_bottom' => 4, 'default_font_size' => 8, 'urdu_font' => $d['look']['urdu_font'] ?? null]);

        // pass 1 on a tall page to measure, pass 2 on the exact height so the roll is not wasted
        $probe = $make(2000);
        $probe->WriteHTML($body);
        $height = max(60.0, round($probe->y + 6, 1));

        $mpdf = $make($height);
        $mpdf->WriteHTML($body);

        return ['pdf' => $mpdf->Output('', Destination::STRING_RETURN), 'pages' => $mpdf->page, 'height_mm' => $height];
    }
}
