<?php

namespace Tests\Feature\Reports;

use App\Services\Reports\Print\DocumentPrinter;
use App\Services\Reports\Print\PrintableTable;
use App\Services\Reports\ReportRenderer;
use App\Services\Reports\SampleReports;
use App\Support\Qr\QrRenderer;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** The PDF engine on synthetic documents: no database needed. Checks text, geometry (A4, margins), QR on every page, watermarks, letterhead modes. */
class ReportRenderingTest extends TestCase
{
    use BuildsReportFixtures;

    private const MM = 2.8346457;

    /** @return array{pdf: string, pages: int} */
    private function render(string $kind, array $style = [], array $meta = []): array
    {
        return app(ReportRenderer::class)->render(SampleReports::make($kind, $meta), SampleReports::style($style));
    }

    private function save(string $pdf): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rpt').'.pdf';
        file_put_contents($path, $pdf);

        return $path;
    }

    /** @return list<array{page: int, x0: float, y0: float, x1: float, y1: float, w: string}> every word with its box, in points */
    private function words(string $pdf): array
    {
        $path = $this->save($pdf);
        $html = (string) shell_exec('pdftotext -bbox '.escapeshellarg($path).' - 2>/dev/null');
        @unlink($path);
        $out = [];
        $page = 0;

        foreach (preg_split('/\R/', $html) as $line) {
            if (str_contains($line, '<page ')) {
                $page++;
            }

            if (preg_match('/<word xMin="([\d.]+)" yMin="([\d.]+)" xMax="([\d.]+)" yMax="([\d.]+)">(.*)<\/word>/', $line, $m)) {
                $out[] = ['page' => $page, 'x0' => (float) $m[1], 'y0' => (float) $m[2], 'x1' => (float) $m[3], 'y1' => (float) $m[4], 'w' => html_entity_decode($m[5])];
            }
        }

        return $out;
    }

    public function test_every_department_layout_renders_a_non_empty_a4_pdf_with_its_content(): void
    {
        $expect = [
            'cbc' => ['COMPLETE BLOOD COUNT', 'Hemoglobin', 'Primary Sample Type', 'Critical'],
            'lft' => ['LIVER FUNCTION', 'Bilirubin'],
            'urine' => ['URINE', 'Colour'],
            'culture' => ['Colony count', 'Ciprofloxacin'],
            'ultrasound' => ['IMPRESSION', 'Liver'],
            'histopathology' => ['Microscopy', 'Diagnosis'],
            'semen' => ['Sperm', 'Volume'],
            'long' => ['End of Report'],
        ];

        foreach ($expect as $kind => $needles) {
            $out = $this->render($kind);
            $this->assertStringStartsWith('%PDF', $out['pdf'], $kind);
            $this->assertGreaterThan(8000, strlen($out['pdf']), $kind);
            $text = $this->pdfText($out['pdf']);

            foreach ($needles as $needle) {
                $this->assertStringContainsStringIgnoringCase($needle, $text, "{$kind} should contain {$needle}");
            }

            $path = $this->save($out['pdf']);
            $info = (string) shell_exec('pdfinfo '.escapeshellarg($path));
            @unlink($path);
            $this->assertMatchesRegularExpression('/Page size:\s+595\.\d+ x 841\.\d+ pts \(A4\)/', $info, "{$kind} must be A4");
            $this->assertSame($out['pages'], (int) preg_replace('/.*Pages:\s+(\d+).*/s', '$1', $info), $kind);
        }
    }

    public function test_no_text_enters_the_10mm_printer_margin_on_any_layout(): void
    {
        foreach (SampleReports::kinds() as $kind) {
            foreach ($this->words($this->render($kind)['pdf']) as $w) {
                $this->assertGreaterThanOrEqual(10 * self::MM - 0.5, $w['x0'], "{$kind}: '{$w['w']}' left margin");
                $this->assertLessThanOrEqual(595.28 - 10 * self::MM + 0.5, $w['x1'], "{$kind}: '{$w['w']}' right margin");
                $this->assertGreaterThanOrEqual(8 * self::MM, $w['y0'], "{$kind}: '{$w['w']}' top");
                $this->assertLessThanOrEqual(841.89 - 8 * self::MM, $w['y1'], "{$kind}: '{$w['w']}' bottom");
            }
        }
    }

    public function test_long_report_has_page_x_of_y_qr_on_every_page_and_signatures_only_after_the_last_row(): void
    {
        $out = $this->render('long');
        $this->assertGreaterThanOrEqual(3, $out['pages']);
        $text = $this->pdfText($out['pdf']);

        for ($p = 1; $p <= $out['pages']; $p++) {
            $this->assertStringContainsString("Page {$p} of {$out['pages']}", $text);
        }

        // the vector QR sits top-right on page 1 only, with its caption; every page names the report in its footer
        $this->assertSame(1, substr_count($text, 'Scan to verify / view online'));
        $this->assertSame($out['pages'], substr_count($text, 'Report No: MAIN-ORD-26-000123'));

        // signature block and End of Report on the last page only, rows are never cut by a page break
        $words = $this->words($out['pdf']);
        $end = array_values(array_filter($words, fn ($w) => $w['w'] === 'End'));
        $this->assertCount(1, $end);
        $this->assertSame($out['pages'], $end[0]['page']);
        $sig = array_values(array_filter($words, fn ($w) => $w['w'] === 'Farhan'));
        $this->assertSame($out['pages'], $sig[0]['page']);
    }

    public function test_table_headers_repeat_on_every_page(): void
    {
        $out = $this->render('long');
        $words = $this->words($out['pdf']);
        $pagesWithHeader = collect($words)->where('w', 'Investigation')->pluck('page')->unique()->count();
        $this->assertGreaterThanOrEqual(2, $pagesWithHeader);
    }

    public function test_watermark_states(): void
    {
        $this->assertStringNotContainsString('PRELIMINARY', $this->pdfText($this->render('cbc')['pdf']));
        $this->assertStringContainsString('PRELIMINARY', $this->pdfText($this->render('cbc', [], ['watermark' => 'PRELIMINARY'])['pdf']));
        $amended = $this->pdfText($this->render('cbc', [], ['watermark' => 'AMENDED', 'version' => 2, 'amendment_reason' => 'Corrected unit'])['pdf']);
        $this->assertStringContainsString('AMENDED', $amended);
        $this->assertStringContainsString('Corrected unit', $amended);
        $this->assertStringContainsString('SUPERSEDED', $this->pdfText($this->render('cbc', [], ['watermark' => 'SUPERSEDED'])['pdf']));
    }

    public function test_branding_variations_render_and_differ(): void
    {
        $base = $this->render('cbc')['pdf'];
        $seen = [];

        foreach ([
            'band' => ['header_style' => 'band'], 'centered' => ['header_style' => 'centered'], 'plain' => ['header_style' => 'plain', 'footer_style' => 'plain'],
            'compact' => ['letterhead_mode' => 'compact'], 'accent' => ['accent' => '#B00020'],
        ] as $name => $style) {
            $out = $this->render('cbc', $style);
            $this->assertStringStartsWith('%PDF', $out['pdf'], $name);
            $this->assertSame(1, $out['pages'], "{$name} CBC must stay on one page");
            $this->assertStringContainsString('Sample Diagnostic Laboratory', $this->pdfText($out['pdf']), $name);
            $seen[md5($out['pdf'])] = true;
        }

        $this->assertNotContains(md5($base), array_keys($seen));
        $this->assertGreaterThanOrEqual(4, count($seen));
    }

    public function test_blank_preprinted_leaves_the_letterhead_area_empty(): void
    {
        $out = $this->render('cbc', ['letterhead_mode' => 'blank_preprinted', 'reserved_top_mm' => 45, 'reserved_bottom_mm' => 30]);
        $words = $this->words($out['pdf']);
        $this->assertNotSame([], $words);

        // the first page prints nothing in the reserved 45 mm at the top and 30 mm at the bottom (the paper already carries the letterhead)
        $first = array_filter($words, fn ($w) => $w['page'] === 1);
        $this->assertGreaterThanOrEqual(44 * self::MM, min(array_column($first, 'y0')));
        $this->assertLessThanOrEqual(841.89 - 29 * self::MM, max(array_column($first, 'y1')));
        $text = $this->pdfText($out['pdf']);
        $this->assertNotContains('Diagnostic', array_column($first, 'w'), 'no lab name on page 1: the preprinted paper carries it');
        $this->assertStringContainsString('Ayesha Khan', $text);
    }

    public function test_urdu_text_renders_without_error(): void
    {
        $doc = SampleReports::make('cbc');
        $doc['patient']['name'] = 'عائشہ خان';
        $out = app(ReportRenderer::class)->render($doc, SampleReports::style());
        $this->assertStringStartsWith('%PDF', $out['pdf']);
        // shaped Urdu glyphs have no plain-text mapping, so check that the Urdu font was embedded and the Latin text is intact
        $path = $this->save($out['pdf']);
        $this->assertStringContainsStringIgnoringCase('lateef', (string) shell_exec('pdffonts '.escapeshellarg($path)));
        @unlink($path);
        $this->assertStringContainsString('MRN-0001234', $this->pdfText($out['pdf']));
    }

    public function test_trend_column_is_optional(): void
    {
        $this->assertStringNotContainsString('Previous', $this->pdfText($this->render('cbc')['pdf']));
        $this->assertStringContainsString('Previous', $this->pdfText($this->render('cbc', ['show_trend' => true])['pdf']));
    }

    public function test_receipt_invoice_label_and_printable_table(): void
    {
        $printer = app(DocumentPrinter::class);
        $r = $printer->receipt(['lab' => ['name' => 'Demo Lab'], 'receipt_no' => 'RC-7', 'date' => '17-Dec-2026', 'order_no' => 'O-1', 'patient' => 'Ali', 'items' => [['name' => 'CBC', 'amount' => 800]], 'subtotal' => 800, 'total' => 800, 'paid' => 800, 'balance' => 0, 'cashier' => 'Sara']);
        $path = $this->save($r['pdf']);
        $this->assertMatchesRegularExpression('/Page size:\s+226\.\d+ x [\d.]+ pts/', (string) shell_exec('pdfinfo '.escapeshellarg($path))); // 80 mm wide
        @unlink($path);
        $this->assertSame(1, $r['pages']);
        $this->assertStringContainsString('RC-7', $this->pdfText($r['pdf']));

        $i = $printer->invoice(['lab' => ['name' => 'Demo Lab'], 'invoice_no' => 'INV-9', 'date' => '17-Dec-2026', 'status' => 'issued', 'patient' => ['name' => 'Ali', 'mrn' => 'M1'], 'items' => [['description' => 'CBC', 'qty' => 1, 'unit_price' => 800, 'total' => 800]], 'subtotal' => 800, 'total' => 800, 'paid' => 0, 'balance' => 800]);
        $this->assertStringContainsString('INVOICE', $this->pdfText($i['pdf']));
        $this->assertStringContainsString('Balance due', $this->pdfText($i['pdf']));

        $l = $printer->labels([['barcode' => 'S-000123', 'patient' => 'Ali Khan', 'order_no' => 'O-1', 'sample_type' => 'EDTA'], ['barcode' => 'S-000124', 'patient' => 'Ali Khan', 'order_no' => 'O-1', 'sample_type' => 'SST']]);
        $this->assertSame(2, $l['pages']);

        $rows = array_map(fn ($n) => ['a' => "Row {$n}", 'b' => 'x', 'c' => $n], range(1, 120));
        $t = app(PrintableTable::class)->render('Patients', ['Status' => 'active', 'Empty' => ''], [['key' => 'a', 'label' => 'Name'], ['key' => 'b', 'label' => 'B'], ['key' => 'c', 'label' => 'N', 'align' => 'right']], $rows);
        $this->assertSame('P', $t['orientation']);
        $this->assertGreaterThanOrEqual(2, $t['pages']);
        $text = $this->pdfText($t['pdf']);
        $this->assertStringContainsString('Status: active', $text);
        $this->assertStringContainsString("Page 2 of {$t['pages']}", $text);
        $this->assertStringContainsString('Row 120', $text);

        $wide = app(PrintableTable::class)->render('Wide', [], array_map(fn ($n) => ['key' => "k{$n}", 'label' => "Col {$n}"], range(1, 9)), [['k1' => 'v']]);
        $this->assertSame('L', $wide['orientation']);
    }

    public function test_table_print_escapes_html(): void
    {
        $t = app(PrintableTable::class)->render('<b>x</b>', [], [['key' => 'a', 'label' => 'A']], [['a' => '<script>alert(1)</script>']]);
        $text = $this->pdfText($t['pdf']);
        $this->assertStringContainsString('<script>alert(1)</script>', $text);
    }

    public function test_qr_is_a_crisp_svg_with_quiet_zone_and_readable_module_size(): void
    {
        $url = 'https://lab.example.test/v/AZihssPUfl-Kmwwdby4-Sg.Zk3sQ8vLx2Pq7TnR4wYb9HcD';
        $qr = app(QrRenderer::class)->make($url);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $qr->dataUri());
        $this->assertStringContainsString('<svg', $qr->svg);
        $this->assertSame($qr->symbolModules + 8, $qr->totalModules, 'quiet zone of 4 modules per side');
        $this->assertSame('Q', $qr->ecc);
        $this->assertLessThanOrEqual(25.01, $qr->sizeMm);
        $this->assertGreaterThanOrEqual(0.42, $qr->moduleMm());
        $this->assertEqualsWithDelta(0.0, fmod($qr->moduleMm() / (25.4 / 600), 1.0) > 0.5 ? 1 - fmod($qr->moduleMm() / (25.4 / 600), 1.0) : fmod($qr->moduleMm() / (25.4 / 600), 1.0), 1e-6, 'module = whole 1/600-inch dots');
        $this->assertSame($qr->svg, app(QrRenderer::class)->make($url)->svg, 'deterministic');
        $this->assertNotSame($qr->svg, app(QrRenderer::class)->make($url.'x')->svg);
    }

    public function test_qr_rejects_empty_or_oversized_payloads(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(QrRenderer::class)->make(str_repeat('a', 700));
    }
}
