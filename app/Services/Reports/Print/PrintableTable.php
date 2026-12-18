<?php

namespace App\Services\Reports\Print;

use App\Services\Reports\Pdf\PdfFactory;
use App\Services\Reports\Pdf\Text;
use App\Support\Fonts\UrduFonts;
use InvalidArgumentException;
use Mpdf\Output\Destination;

/**
 * Generic "print this list" renderer for any tabular screen. Takes a title, a filter summary, column definitions and rows; picks landscape when the
 * columns do not fit portrait; repeats the header row on every page; page X of Y; margins 10 mm.
 *
 * columns: list of ['key' => 'name', 'label' => 'Name', 'align' => 'left|right|center', 'width' => relative weight (default 1)]
 * rows:    list of assoc arrays (missing keys print empty; scalars only, everything is escaped)
 */
class PrintableTable
{
    public function __construct(private readonly PdfFactory $factory) {}

    /**
     * @param  list<array<string, mixed>>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $opts  orientation (auto|P|L), lab_name, generated_by, accent
     * @return array{pdf: string, pages: int, orientation: string}
     */
    public function render(string $title, array $filters, array $columns, array $rows, array $opts = []): array
    {
        if ($columns === []) {
            throw new InvalidArgumentException('At least one column is required.');
        }

        if (count($rows) > (int) config('reports.print.max_rows', 5000)) {
            throw new InvalidArgumentException('Too many rows to print; narrow the filters.');
        }

        $orientation = $this->orientation($columns, $opts['orientation'] ?? 'auto');
        $accent = Text::colour($opts['accent'] ?? null);
        $lab = Text::e($opts['lab_name'] ?? config('app.name'));
        $now = now()->format('d-M-Y H:i');

        $mpdf = $this->factory->make(['orientation' => $orientation, 'margin_top' => 22, 'margin_bottom' => 14, 'margin_header' => 8, 'margin_footer' => 6, 'default_font_size' => 9]);
        $mpdf->SetHTMLHeader('<div style="border-bottom:0.4mm solid '.$accent.';font-size:8pt;color:#555;"><b style="font-size:11pt;color:#000;">'.Text::e($title).'</b><br>'.$lab.'</div>');
        $mpdf->SetHTMLFooter('<table width="100%" style="font-size:7.5pt;color:#555;border-top:0.2mm solid #bbb;"><tr><td>Printed '.$now.(isset($opts['generated_by']) ? ' by '.Text::e($opts['generated_by']) : '').'</td><td align="right">Page {PAGENO} of {nbpg}</td></tr></table>');

        $total = array_sum(array_map(fn ($c) => (float) ($c['width'] ?? 1), $columns)) ?: 1;
        $html = '<style>body{font-size:8.5pt;} table.t{border-collapse:collapse;width:100%;} table.t th{background:'.Text::tint($accent, 0.12).';border-bottom:0.4mm solid '.$accent.';text-align:left;padding:1.2mm;font-size:8pt;}'
            .' table.t td{border-bottom:0.15mm solid #ccc;padding:1mm 1.2mm;vertical-align:top;} tr{page-break-inside:avoid;} '.UrduFonts::pdfCss().'</style>';

        $summary = [];
        foreach ($filters as $label => $value) {
            if ($value !== null && $value !== '' && $value !== []) {
                $summary[] = '<b>'.Text::e($label).':</b> '.Text::e(is_array($value) ? implode(', ', $value) : $value);
            }
        }
        $html .= '<div style="font-size:8pt;margin-bottom:2mm;color:#333;">'.($summary === [] ? 'Filters: none (all records)' : 'Filters: '.implode(' &nbsp;|&nbsp; ', $summary)).' &nbsp;|&nbsp; <b>'.count($rows).'</b> row(s)</div>';

        $html .= '<table class="t"><thead><tr>';
        foreach ($columns as $c) {
            $html .= '<th width="'.round(((float) ($c['width'] ?? 1)) / $total * 100, 1).'%" align="'.$this->align($c).'">'.Text::e($c['label'] ?? $c['key']).'</th>';
        }
        $html .= '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($columns as $c) {
                $v = $row[$c['key']] ?? '';
                $html .= '<td align="'.$this->align($c).'">'.Text::e(is_scalar($v) || $v === null ? $v : json_encode($v)).'</td>';
            }
            $html .= '</tr>';
        }

        if ($rows === []) {
            $html .= '<tr><td colspan="'.count($columns).'" align="center" style="padding:6mm;color:#777;">No records match these filters.</td></tr>';
        }

        $mpdf->WriteHTML($html.'</tbody></table>');

        return ['pdf' => $mpdf->Output('', Destination::STRING_RETURN), 'pages' => $mpdf->page, 'orientation' => $orientation];
    }

    private function orientation(array $columns, string $want): string
    {
        if (in_array($want, ['P', 'L'], true)) {
            return $want;
        }

        // ~ 28 mm minimum per column on 190 mm printable width
        return count($columns) > 7 || array_sum(array_map(fn ($c) => (float) ($c['width'] ?? 1), $columns)) > 8.5 ? 'L' : 'P';
    }

    private function align(array $c): string
    {
        return in_array($c['align'] ?? 'left', ['left', 'right', 'center'], true) ? $c['align'] ?? 'left' : 'left';
    }
}
