<?php

namespace App\Services\Reports\Print;

use App\Services\Reports\Pdf\PdfFactory;
use App\Services\Reports\Pdf\Text;
use App\Support\Fonts\UrduFonts;
use App\Support\Qr\QrRenderer;
use Mpdf\Output\Destination;

/**
 * The printed invoice / receipt in three paper formats, in colour or pure black and white:
 *   thermal  80 mm (or 58 mm, `look.thermal_width`) roll (height measured, no wasted paper)
 *   a5       148 x 210 mm portrait, the paper-saving default for 3-8 line invoices
 *   a4       210 x 297 mm
 * A long list continues on the next page(s) with a slim repeated header and a repeated column header. mPDF has no flexbox, so the
 * design is built from tables: one accent colour, light tints (dropped in mono), hierarchy by weight, rules and borders.
 */
class InvoiceLayout
{
    public const FORMATS = ['thermal', 'a5', 'a4'];

    public const COLOUR_MODES = ['colour', 'mono'];

    /** Paper turn of the A4 / A5 formats (a roll has none). */
    public const ORIENTATIONS = ['portrait', 'landscape'];

    /** Common receipt printers, mm. */
    public const THERMAL_WIDTHS = [80, 58];

    public function __construct(private readonly PdfFactory $factory, private readonly ?QrRenderer $qr = null) {}

    /**
     * @param  array<string, mixed>  $d  see PrintDataBuilder::invoice() (every key optional)
     * @return array{pdf: string, pages: int, height_mm?: float}
     */
    public function render(array $d, string $format = 'a4', bool $mono = false, string $title = 'INVOICE'): array
    {
        $format = in_array($format, self::FORMATS, true) ? $format : 'a4';
        $p = $this->palette($d, $mono);

        if ($format === 'thermal') {
            // a receipt printer only knows black: a tint or a grey text comes out as loose dots
            $p = ['tint' => '#FFFFFF', 'tint2' => '#FFFFFF', 'mute' => '#222222'] + $p;
        }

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

    /** @return array{0: string, 1: string} PAID|FREE|INSURANCE|PARTIAL|DUE|VOID and its colour */
    private function status(array $d, array $p): array
    {
        $total = (float) ($d['total'] ?? 0);
        $paid = (float) ($d['paid'] ?? 0);
        $balance = (float) ($d['balance'] ?? max(0, $total - $paid));
        $raw = strtolower((string) ($d['status'] ?? ''));

        [$word, $col] = match (true) {
            in_array($raw, ['void', 'cancelled', 'canceled'], true) => ['VOID', '#6B7280'],
            $total <= 0.004 && (float) ($d['discount'] ?? 0) > 0 => ['FREE', '#1B7F3B'],
            $paid <= 0.004 && $balance <= 0.004 && (float) ($d['insurer_share'] ?? 0) > 0 => ['INSURANCE', '#1B7F3B'],   // nothing taken at the counter: not "paid"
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

    /** Patient online-access block: QR beside aligned Login ID / Temporary password / Portal URL rows. Never printed on a void invoice. */
    private function portal(array $d, array $p, string $format): string
    {
        $portal = $d['portal'] ?? null;

        if (! is_array($portal) || empty($portal['url']) || $this->isVoid($d)) {
            return '';
        }

        $big = $format === 'a4';
        $thermal = $format === 'thermal';
        $qr = $this->qrImg((string) $portal['url'], $thermal ? 24.0 : ($big ? 28.0 : 23.0));
        $fs = $thermal ? '7.5pt' : ($big ? '9pt' : '8pt');
        $mute = $p['mute'];
        $head = '<b style="color:'.$p['accent'].';font-size:'.($thermal ? '8pt' : '9pt').';">Online access to your reports</b>';
        $url = (string) $portal['url'];
        $urlSize = strlen($url) > 44 ? ($thermal ? '6.2pt' : '7.4pt') : $fs;
        $state = $portal['state'] ?? '';
        $rows = [['Portal', '<span style="font-size:'.$urlSize.';white-space:nowrap;"><b>'.Text::e($url).'</b></span>'], ['Login ID', '<b>'.Text::e($portal['login'] ?? '').'</b>']];

        if ($state === 'temp') {
            $rows[] = [($portal['forced'] ?? true) ? 'Temporary password' : 'Password', '<b style="font-size:'.($thermal ? '9pt' : '10.5pt').';">'.Text::e($portal['password'] ?? '').'</b>'];
        }

        $note = match ($state) {
            'temp' => 'First sign-in asks for your date of birth (or the last 4 digits of your phone)'.(($portal['forced'] ?? true) ? ' and a new password' : '').'.'.(! empty($portal['expires_at']) ? ' Valid until '.Text::e($portal['expires_at']).'.' : ''),
            'own' => 'Use your own password. If you forgot it, ask at the counter to reset it.',
            default => 'Your password has expired. Ask at the counter for a new one.',
        };
        $box = 'border:0.3mm solid '.($p['mono'] ? '#000' : $p['accent']).';background:'.$p['tint'].';';
        $noteHtml = '<div style="font-size:'.($thermal ? '6.5pt' : '7.3pt').';color:'.$mute.';margin-top:1mm;">'.$note.'</div>';

        if ($thermal) {
            $kv = '';

            foreach ($rows as [$k, $v]) {
                $kv .= $k === 'Portal' ? '<div style="margin-top:0.5mm;">'.$v.'</div>' : '<div>'.$k.': '.$v.'</div>';
            }

            return '<table width="100%" style="'.$box.'margin-top:2mm;page-break-inside:avoid;"><tr><td style="text-align:center;padding:1.5mm 1mm 0 1mm;">'.$qr.'</td></tr><tr><td style="font-size:'.$fs.';padding:1mm 1.5mm 1.5mm 1.5mm;text-align:center;">'.$head.$kv.$noteHtml.'</td></tr></table>';
        }

        $kv = '<table cellspacing="0" cellpadding="0" style="width:100%;">';

        foreach ($rows as [$k, $v]) {
            $kv .= '<tr><td style="width:'.($big ? 38 : 33).'mm;color:'.$mute.';font-size:'.($big ? '8.3pt' : '7.5pt').';padding:0.9mm 0;">'.$k.'</td><td style="font-size:'.$fs.';padding:0.9mm 0;">'.$v.'</td></tr>';
        }

        $kv .= '</table>';

        return '<table width="100%" cellspacing="0" style="'.$box.'page-break-inside:avoid;"><tr><td style="width:'.($big ? 36 : 29).'mm;text-align:center;vertical-align:middle;padding:2.5mm;">'.$qr.'</td><td style="vertical-align:middle;padding:2.5mm 3mm 2.5mm 0;">'.$head.'<div style="font-size:1pt;line-height:1.5mm;">&nbsp;</div>'.$kv.$noteHtml.'</td></tr></table>';
    }

    /** The same login in about half the height, for a page that is nearly full. */
    private function portalSmall(array $d, array $p, string $fallback): string
    {
        $portal = $d['portal'];
        $url = (string) $portal['url'];
        $pass = match ($portal['state'] ?? '') {
            'temp' => ' &nbsp; '.(($portal['forced'] ?? true) ? 'Temporary password' : 'Password').': <b style="font-size:9pt;">'.Text::e($portal['password'] ?? '').'</b>',
            'own' => '',
            default => '<br>Your password has expired. Ask at the counter for a new one.',
        };
        $note = match ($portal['state'] ?? '') {
            'temp' => '<br><span style="font-size:6.6pt;color:'.$p['mute'].';">First sign-in asks for your date of birth (or last 4 digits of your phone)'.(! empty($portal['expires_at']) ? '. Valid until '.Text::e($portal['expires_at']) : '').'.</span>',
            'own' => '<br><span style="font-size:6.6pt;color:'.$p['mute'].';">Use your own password. If you forgot it, ask at the counter to reset it.</span>',
            default => '',
        };
        $qr = $this->qrImg($url, 17.0);

        return $qr === '' ? $fallback : '<table width="100%" cellspacing="0" style="border:0.3mm solid '.($p['mono'] ? '#000' : $p['accent']).';background:'.$p['tint'].';page-break-inside:avoid;"><tr><td style="width:20mm;text-align:center;vertical-align:middle;padding:0.8mm;">'.$qr.'</td>'
            .'<td style="vertical-align:middle;padding:0.8mm 1.5mm 0.8mm 0.5mm;font-size:7.4pt;line-height:1.3;"><b style="color:'.$p['accent'].';">Online access to your reports</b><br><b>'.Text::e($url).'</b><br>Login ID: <b>'.Text::e($portal['login'] ?? '').'</b>'.$pass.$note.'</td></tr></table>';
    }

    private function isVoid(array $d): bool
    {
        return in_array(strtolower((string) ($d['status'] ?? '')), ['void', 'cancelled', 'canceled'], true);
    }

    /** Payments received (date, method, receipt no, amount, optional received-by) for the A4/A5 body; null when there are none. */
    private function payments(array $d, array $p, string $format): string
    {
        $rows = array_values($d['payments'] ?? []);

        if ($rows === [] || $this->isVoid($d)) {
            return '';
        }

        $big = $format === 'a4';
        $by = $big && (bool) array_filter($rows, fn ($r) => ! empty($r['by']));
        $th = 'font-size:'.($big ? '7.5pt' : '6.8pt').';color:'.$p['mute'].';text-transform:uppercase;text-align:left;padding:0.8mm 1mm;border-bottom:0.3mm solid '.$p['accent'].';';
        $td = 'padding:1mm;border-bottom:0.15mm solid '.$p['line'].';font-size:'.($big ? '8.5pt' : '7.6pt').';';
        $h = '<div class="lbl" style="font-weight:bold;color:'.$p['ink'].';margin-bottom:1mm;">Payments received</div><table width="100%" cellspacing="0"><tr><th style="'.$th.($by ? 'width:19mm;' : '').'">Date</th><th style="'.$th.'">Method</th><th style="'.$th.($by ? 'width:25mm;' : '').'">Receipt</th>'.($by ? '<th style="'.$th.'">By</th>' : '').'<th style="'.$th.'text-align:right;">Amount</th></tr>';

        foreach ($rows as $r) {
            $h .= '<tr><td nowrap="nowrap" style="'.$td.'white-space:nowrap;">'.Text::e($r['date'] ?? '').'</td><td nowrap="nowrap" style="'.$td.'white-space:nowrap;">'.Text::e($r['method'] ?? '').'</td><td nowrap="nowrap" style="'.$td.'white-space:nowrap;">'.Text::e($r['receipt_no'] ?? '').'</td>'.($by ? '<td style="'.$td.'font-size:7pt;line-height:1.1;">'.Text::e(mb_strimwidth((string) ($r['by'] ?? ''), 0, 26, '…')).'</td>' : '').'<td style="'.$td.'text-align:right;"><b>'.self::money($r['amount'] ?? 0).'</b></td></tr>';
        }

        return $h.'</table>';
    }

    /** Optional "Samples" table (sample type, tube, barcode); empty when the lab switch is off or nothing is collected yet. */
    private function samples(array $d, array $p, string $format): string
    {
        $rows = array_values($d['samples'] ?? []);

        if ($rows === []) {
            return '';
        }

        $big = $format === 'a4';
        $th = 'font-size:'.($big ? '7.5pt' : '6.8pt').';color:'.$p['mute'].';text-transform:uppercase;text-align:left;padding:0.8mm 1mm;border-bottom:0.3mm solid '.$p['accent'].';';
        $td = 'padding:1mm;border-bottom:0.15mm solid '.$p['line'].';font-size:'.($big ? '8.5pt' : '7.6pt').';';
        $h = '<div class="lbl" style="font-weight:bold;color:'.$p['ink'].';margin-bottom:1mm;">Samples collected</div><table width="100%" cellspacing="0"><tr><th style="'.$th.'">Sample</th><th style="'.$th.'">Tube</th><th style="'.$th.'">Barcode / ID</th></tr>';

        foreach ($rows as $r) {
            $h .= '<tr><td style="'.$td.'">'.Text::e($r['type'] ?? '').'</td><td style="'.$td.'">'.Text::e($r['tube'] ?? '').'</td><td style="'.$td.'"><b>'.Text::e($r['barcode'] ?? '').'</b></td></tr>';
        }

        return $h.'</table>';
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
    private function contHeader(array $d, array $p, string $title, bool $narrow = false): string
    {
        // always one line: its room is fixed, a second line would run into the table below it
        $cut = fn (mixed $v, int $n) => Text::e(mb_strimwidth((string) $v, 0, $n, '…'));

        return '<table width="100%" style="border-bottom:0.5mm solid '.$p['accent'].';font-size:'.($narrow ? '7.4pt' : '8.5pt').';"><tr><td style="white-space:nowrap;"><b style="color:'.$p['accent'].';">'.$cut($p['name'], $narrow ? 30 : 44).'</b></td>'
            .'<td class="r" style="white-space:nowrap;"><b>'.Text::e($title).' '.Text::e($d['invoice_no'] ?? '').'</b> &nbsp;<span class="mute">'.$cut($d['patient']['name'] ?? '', $narrow ? 24 : 34).($narrow ? '' : ' &middot; '.Text::e($d['date'] ?? '')).' &middot; continued</span></td></tr></table>';
    }

    private function info(array $d, array $p, string $format): string
    {
        $pt = $d['patient'] ?? [];
        $ageSex = trim(implode(' / ', array_filter([$pt['age'] ?? '', $pt['sex'] ?? ''])));
        $a4 = $format === 'a4' || ($d['look']['orientation'] ?? 'portrait') === 'landscape';   // one row of facts fits a landscape A5 too
        $td = 'background:'.$p['tint'].';border:0.2mm solid '.$p['line'].';padding:2mm 2.5mm;vertical-align:top;';
        $cell = fn (string $label, string $val, string $w = '', int $span = 1) => '<td '.($span > 1 ? 'colspan="'.$span.'" ' : '').'style="'.$td.($w !== '' ? 'width:'.$w.';' : '').'"><span class="lbl">'.$label.'</span><br><b>'.($val === '' ? '-' : $val).'</b></td>';
        $patient = '<td style="'.$td.($a4 ? 'width:34%;' : 'width:50%;').'"><span class="lbl">Patient</span><br><b style="font-size:'.($a4 ? '11pt' : '10pt').';">'.Text::e($pt['name'] ?? '').'</b><br><span class="mute" style="font-size:0.92em;">'.(str_starts_with(strtoupper((string) ($pt['mrn'] ?? '')), 'MRN') ? '' : 'MRN ').Text::e($pt['mrn'] ?? '-').($ageSex !== '' ? ' &middot; '.Text::e($ageSex) : '').(! empty($pt['phone']) ? '<br>'.Text::e($pt['phone']) : '').'</span></td>';
        $order = Text::e($d['order_no'] ?? '');
        $ref = Text::e($d['referrer'] ?? '');
        $ready = Text::e($d['ready_at'] ?? '');

        if ($a4) {
            $grid = '<tr>'.$patient.$cell('Order', $order, '20%').$cell('Referred by', $ref, '26%').$cell('Report ready', $ready, '20%').'</tr>';
        } else {
            $grid = '<tr>'.$patient.$cell('Order', $order, '50%').'</tr><tr>'.$cell('Referred by', $ref, '50%').$cell('Report ready', $ready, '50%').'</tr>';
        }

        return '<table width="100%" style="margin-top:3mm;border-collapse:collapse;table-layout:fixed;" cellspacing="0">'.$grid.'</table>';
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

    /** "Discount (Staff and family)": the kind of discount, when all of it was of one or two kinds. */
    private static function discountLabel(array $d): string
    {
        $kinds = (array) ($d['discount_kinds'] ?? []);

        return $kinds === [] || count($kinds) > 2 ? 'Discount' : 'Discount ('.Text::e(mb_strimwidth(implode(', ', $kinds), 0, 40, '…')).')';
    }

    private static function insurerLabel(array $d): string
    {
        return empty($d['insurer']) ? 'Paid by insurance' : 'Insurance ('.Text::e(mb_strimwidth((string) $d['insurer'], 0, 30, '…')).')';
    }

    private function totals(array $d, array $p, string $format): string
    {
        [$word, $col] = $this->status($d, $p);
        $void = in_array($d['status'] ?? '', ['void', 'cancelled'], true);   // a cancelled invoice asks for nothing
        $big = $format === 'a4';
        $row = fn (string $l, string $v, bool $b = false, string $extra = '') => '<tr><td style="padding:0.8mm 1.5mm;'.$extra.'">'.($b ? '<b>'.$l.'</b>' : $l).'</td><td class="r" style="padding:0.8mm 1.5mm;'.$extra.'">'.($b ? '<b>'.$v.'</b>' : $v).'</td></tr>';
        $t = '<table width="100%" cellspacing="0">'.$row('Subtotal', self::money($d['subtotal'] ?? 0));

        if ((float) ($d['discount'] ?? 0) > 0) {
            $t .= $row(self::discountLabel($d), '-'.self::money($d['discount']));
        }

        if ((float) ($d['tax'] ?? 0) > 0) {
            $t .= $row('Tax', self::money($d['tax']));
        }

        $t .= '<tr><td colspan="2" style="border-top:0.5mm solid '.$p['accent'].';font-size:1pt;line-height:1pt;">&nbsp;</td></tr>'
            .$row('Total', self::money($d['total'] ?? 0), true, 'font-size:'.($big ? '12pt' : '10.5pt').';')
            .((float) ($d['insurer_share'] ?? 0) > 0 ? $row(self::insurerLabel($d), '-'.self::money($d['insurer_share'])) : '')
            .$row('Paid', self::money($d['paid'] ?? 0))
            .$row('Balance due', self::money($void ? 0 : $d['balance'] ?? 0), true, 'background:'.$p['tint2'].';');

        $paidOn = $word === 'PAID' && ! empty($d['paid_on']) ? '<div style="font-size:'.($big ? '8.3pt' : '7.5pt').';color:'.$p['mute'].';margin-top:1mm;text-align:right;">Paid in full on <b style="color:'.$p['ink'].';">'.Text::e($d['paid_on']).'</b></div>' : '';
        $t .= '<tr><td colspan="2" style="padding:2.5mm 0 0 0;text-align:right;"><table align="right" style="border:0.7mm solid '.$col.';"><tr><td style="color:'.$col.';font-size:'.($big ? '14pt' : '12pt').';font-weight:bold;letter-spacing:0.8mm;padding:0.8mm 5mm;">'.$word.'</td></tr></table>'.$paidOn.'</td></tr></table>';

        return $t;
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
        $mpdf = $this->factory->make(['format' => $a4 ? 'A4' : 'A5', 'orientation' => ($d['look']['orientation'] ?? 'portrait') === 'landscape' ? 'L' : 'P', 'margin_left' => $a4 ? 12 : 8, 'margin_right' => $a4 ? 12 : 8, 'margin_top' => $a4 ? 12 : 8, 'margin_bottom' => $a4 ? 24 : 21, 'margin_header' => 6, 'margin_footer' => $a4 ? 7 : 5,
            'default_font_size' => $a4 ? 9.5 : 8.3, 'urdu_font' => $d['look']['urdu_font'] ?? null]);
        $mpdf->SetHTMLFooter($this->footer($d, $p, $format, true));
        $mpdf->WriteHTML($this->css($p, $format));

        $first = $this->head($d, $p, $format, $title).$this->info($d, $p, $format);
        $mpdf->WriteHTML($first);

        // pages 2+ carry the slim header (set after page 1 is already started, so page 1 keeps its full letterhead and tight margin)
        $mpdf->SetTopMargin($a4 ? 20 : 17);
        $mpdf->SetHTMLHeader($this->contHeader($d, $p, $title, ! $a4 && ($d['look']['orientation'] ?? 'portrait') !== 'landscape'));

        $mpdf->WriteHTML($this->itemsTable($d, $p, $format));

        $left = $this->payments($d, $p, $format);
        $left = $left !== '' ? '<table width="100%" cellspacing="0"><tr><td style="padding:0 0 5mm 0;">'.$left.'</td></tr></table>' : '';
        $left .= $this->samples($d, $p, $format);

        if (($d['notes'] ?? '') !== '') {
            $left .= '<div style="font-size:7.8pt;margin-top:2mm;" class="mute"><b>Notes:</b> '.Text::nl2br($d['notes']).'</div>';
        }

        $bottom = fn (string $left) => '<table width="100%" style="margin-top:4mm;page-break-inside:avoid;" cellspacing="0"><tr><td style="width:'.($left === '' ? '1' : ($format === 'a4' ? '56' : '60')).'%;vertical-align:top;padding-right:'.($left === '' ? '0' : ($format === 'a4' ? '5mm' : '4mm')).';">'.$left.'</td><td style="vertical-align:top;">'.$this->totals($d, $p, $format).'</td></tr></table>';
        $body = $bottom($left);
        $portal = $this->portal($d, $p, $format);

        if ($portal !== '') {
            $below = fn (string $box) => '<div style="margin-top:4mm;">'.$box.'</div>';
            $room = $mpdf->PageBreakTrigger - $mpdf->y - 0.5;
            $need = fn (string $html) => (float) $mpdf->_getHtmlHeight($html);
            $total = $need($body);
            $page = $body.$below($portal);

            // the login box never goes to a page of its own while there is room for it here: first smaller, then beside the totals
            if ($total <= $room && $total + $need($below($portal)) > $room) {
                $small = $this->portalSmall($d, $p, $portal);
                $beside = $bottom(($left === '' ? '' : $left.'<div style="font-size:1pt;line-height:3mm;">&nbsp;</div>').$small);

                $page = match (true) {
                    $total + $need($below($small)) <= $room => $body.$below($small),
                    $need($beside) <= $room => $beside,
                    default => $page,
                };
            }

            $body = $page;
        }

        $mpdf->WriteHTML($body);

        return ['pdf' => $mpdf->Output('', Destination::STRING_RETURN), 'pages' => $mpdf->page];
    }

    private function thermalPayments(array $d, array $p): string
    {
        $rows = array_values($d['payments'] ?? []);

        if ($rows === [] || $this->isVoid($d)) {
            return '';
        }

        $h = '<div style="margin-top:1.5mm;font-size:7pt;"><b>PAYMENTS RECEIVED</b></div><table width="100%" style="font-size:7.2pt;">';

        foreach ($rows as $r) {
            $h .= '<tr><td style="border-bottom:0.1mm dotted #777;">'.Text::e($r['date'] ?? '').' '.Text::e($r['method'] ?? '').'<br><span class="mute" style="font-size:6.6pt;">'.Text::e($r['receipt_no'] ?? '').(! empty($r['by']) ? ' &middot; '.Text::e($r['by']) : '').'</span></td><td class="r" style="border-bottom:0.1mm dotted #777;width:20mm;"><b>'.self::money($r['amount'] ?? 0).'</b></td></tr>';
        }

        return $h.'</table>';
    }

    private function thermalSamples(array $d, array $p): string
    {
        $rows = array_values($d['samples'] ?? []);

        if ($rows === []) {
            return '';
        }

        $h = '<div style="margin-top:1.5mm;font-size:7pt;"><b>SAMPLES</b></div><table width="100%" style="font-size:7.2pt;">';

        foreach ($rows as $r) {
            $h .= '<tr><td>'.Text::e(trim(($r['type'] ?? '').(! empty($r['tube']) ? ' / '.$r['tube'] : ''))).'</td><td class="r"><b>'.Text::e($r['barcode'] ?? '').'</b></td></tr>';
        }

        return $h.'</table>';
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

        $body .= '</table>'.$sep.'<table width="100%">'.$kv('Subtotal', self::money($d['subtotal'] ?? 0)).((float) ($d['discount'] ?? 0) > 0 ? $kv(self::discountLabel($d), '-'.self::money($d['discount'])) : '').((float) ($d['tax'] ?? 0) > 0 ? $kv('Tax', self::money($d['tax'])) : '')
            .'<tr><td style="font-size:10.5pt;"><b>TOTAL</b></td><td class="r" style="font-size:10.5pt;"><b>'.self::money($d['total'] ?? 0).'</b></td></tr>'
            .((float) ($d['insurer_share'] ?? 0) > 0 ? $kv(self::insurerLabel($d), '-'.self::money($d['insurer_share'])) : '')
            .$kv('Paid', self::money($d['paid'] ?? 0))
            .'<tr><td><b>Balance</b></td><td class="r"><b>'.self::money(in_array($d['status'] ?? '', ['void', 'cancelled'], true) ? 0 : $d['balance'] ?? 0).'</b></td></tr></table>'
            .'<table align="center" style="margin-top:1.5mm;border:0.6mm solid '.$col.';"><tr><td style="color:'.$col.';font-size:11pt;font-weight:bold;letter-spacing:0.7mm;padding:0.5mm 4mm;">'.$word.'</td></tr></table>'
            .($word === 'PAID' && ! empty($d['paid_on']) ? '<div class="c" style="font-size:7.3pt;margin-top:0.8mm;">Paid in full on <b>'.Text::e($d['paid_on']).'</b></div>' : '')
            .$this->thermalPayments($d, $p)
            .$this->thermalSamples($d, $p)
            .(! empty($d['ready_at']) ? '<div class="c" style="margin-top:1.5mm;font-size:7.5pt;">Reports ready: <b>'.Text::e($d['ready_at']).'</b></div>' : '')
            .$this->portal($d, $p, 'thermal')
            .$sep.'<div class="c" style="font-size:7pt;">'.(! empty($d['cashier']) ? 'Cashier: '.Text::e($d['cashier']).'<br>' : '').'<b>Thank you for choosing '.Text::e($p['name']).'.</b><br>Keep this to collect your reports.<br>Computer generated - no signature required.</div>';

        $width = in_array((int) ($d['look']['thermal_width'] ?? 80), self::THERMAL_WIDTHS, true) ? (int) ($d['look']['thermal_width'] ?? 80) : 80;
        $side = $width === 58 ? 2.0 : 3.5;   // 58 mm paper prints about 48-54 mm wide
        $make = fn (float $h) => $this->factory->make(['format' => [$width, $h], 'margin_left' => $side, 'margin_right' => $side, 'margin_top' => 4, 'margin_bottom' => 4, 'default_font_size' => 8, 'urdu_font' => $d['look']['urdu_font'] ?? null]);

        // pass 1 on a tall page to measure, pass 2 on the exact height so the roll is not wasted
        $probe = $make(2000);
        $probe->WriteHTML($body);
        $height = max(60.0, round($probe->y + 6, 1));

        $mpdf = $make($height);
        $mpdf->WriteHTML($body);

        return ['pdf' => $mpdf->Output('', Destination::STRING_RETURN), 'pages' => $mpdf->page, 'height_mm' => $height];
    }
}
