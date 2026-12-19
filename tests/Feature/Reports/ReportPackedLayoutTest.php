<?php

namespace Tests\Feature\Reports;

use App\Services\Reports\BrandingResolver;
use App\Services\Reports\ReportRenderer;
use App\Services\Reports\SampleReports;
use ReflectionMethod;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** Page packing: a normal CBC is ONE page, long reports split between rows with a repeated header, the AI block stays whole; mono mode prints pure greyscale. */
class ReportPackedLayoutTest extends TestCase
{
    use BuildsReportFixtures;

    private function section(string $name): array
    {
        $m = new ReflectionMethod(SampleReports::class, $name);

        return $m->invoke(null);
    }

    /** A CBC of about 25 parameters (with headings, unit, range, flag, method) like a real 5-part analyzer print. */
    private function cbc25(): array
    {
        $s = $this->section('cbc');
        $p = new ReflectionMethod(SampleReports::class, 'p');
        $extra = [];

        foreach (['RDW-SD' => ['45', '39 - 46', 'fL'], 'Abs Neutrophils' => ['10.9', '2.0 - 7.0', 'thou/cumm'], 'Abs Lymphocytes' => ['5.0', '1.0 - 3.0', 'thou/cumm'], 'Abs Eosinophils' => ['1.4', '0.02 - 0.5', 'thou/cumm'], 'Abs Monocytes' => ['0.5', '0.2 - 1.0', 'thou/cumm'], 'MPV' => ['9.8', '7.5 - 11.5', 'fL'], 'PDW' => ['12.1', '9 - 17', '%'], 'PCT' => ['0.15', '0.1 - 0.5', '%']] as $n => [$v, $r, $u]) {
            $extra[] = $p->invoke(null, $n, $v, $r, $u, 'normal', 'Electrical impedance');
        }

        $s['rows'] = array_merge($s['rows'], $extra);

        return $s;
    }

    private function doc(array $sections, bool $ai = false): array
    {
        $d = SampleReports::make('cbc');
        $d['sections'] = $sections;

        return $ai ? SampleReports::withAi($d, true) : $d;
    }

    private function render(array $doc, array $style = []): array
    {
        $out = app(ReportRenderer::class)->render($doc, SampleReports::style($style));
        $out['text'] = $this->pdfText($out['pdf']);

        return $out;
    }

    public function test_a_25_parameter_cbc_with_signatures_and_qr_is_exactly_one_page_on_the_default_preset(): void
    {
        $r = $this->render($this->doc([$this->cbc25()]));

        $this->assertSame(1, $r['pages']);
        $this->assertStringContainsString('End of Report', $r['text']);
        $this->assertStringContainsString('PCT', $r['text']);
        $this->assertStringContainsString('Scan to verify', $r['text']);
    }

    public function test_cbc_with_the_ai_block_is_two_pages_at_most_and_the_block_is_not_split(): void
    {
        foreach (['classic', 'modern', 'compact'] as $preset) {
            $r = $this->render($this->doc([$this->cbc25()], true), ['preset' => $preset]);
            $pages = explode("\f", rtrim($r['text'], "\f"));

            $this->assertLessThanOrEqual(2, $r['pages'], $preset);
            $with = array_values(array_filter(array_keys($pages), fn ($i) => str_contains($pages[$i], 'AI-generated interpretation')));
            $this->assertCount(1, $with, "$preset: the AI heading is on one page");
            // the block's first and last lines (warning ... acceptance) sit on that same page: it is never cut across a page break
            $this->assertStringContainsString('Accepted by', $pages[$with[0]], $preset);
            $this->assertStringContainsString('Interpretation', $pages[$with[0]], $preset);
        }
    }

    public function test_long_multi_panel_report_paginates_between_rows_with_a_repeated_header_and_no_stranded_heading(): void
    {
        $r = $this->render($this->doc([$this->section('lft'), $this->section('long'), $this->section('lipid'), $this->section('urine')]));
        $pages = explode("\f", rtrim($r['text'], "\f"));

        $this->assertGreaterThanOrEqual(2, $r['pages']);
        $this->assertLessThanOrEqual(3, $r['pages']);

        foreach ($pages as $i => $text) {
            $this->assertStringContainsString('Investigation', $text, 'every page that carries rows repeats the column header (page '.($i + 1).')');
            $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), fn ($l) => $l !== ''));

            foreach ($lines as $k => $l) {
                if (in_array($l, ['LIPID PROFILE', 'URINE ROUTINE EXAMINATION', 'EXTENDED CHEMISTRY & ENDOCRINE PANEL'], true)) {
                    $this->assertNotEmpty($lines[$k + 1] ?? null, "title '$l' is not the last line of page ".($i + 1));
                    $this->assertStringStartsNotWith('Report No', (string) $lines[$k + 1], "title '$l' is followed by its table");
                }
            }
        }
    }

    public function test_multi_test_visit_packs_a_second_panel_onto_page_one(): void
    {
        $r = $this->render($this->doc([$this->cbc25(), $this->section('urine'), $this->section('lipid')]));
        $first = explode("\f", $r['text'])[0];

        $this->assertStringContainsString('URINE ROUTINE EXAMINATION', $first);
        $this->assertSame(2, $r['pages']);
    }

    public function test_every_preset_keeps_the_cbc_on_one_page_and_ultrasound_within_two(): void
    {
        foreach (['classic', 'modern', 'compact'] as $preset) {
            $this->assertSame(1, $this->render($this->doc([$this->cbc25()]), ['preset' => $preset])['pages'], "cbc $preset");
            $this->assertLessThanOrEqual(2, $this->render(SampleReports::make('ultrasound'), ['preset' => $preset])['pages'], "usg $preset");
        }
    }

    public function test_mono_mode_prints_pure_greyscale_and_colour_mode_does_not(): void
    {
        $doc = $this->doc([$this->cbc25()], true);
        $mono = app(ReportRenderer::class)->render($doc, BrandingResolver::mono(SampleReports::style(['accent' => '#0B5FA5'])));
        $colour = app(ReportRenderer::class)->render($doc, SampleReports::style(['accent' => '#0B5FA5']));

        $this->assertSame(0, $this->colouredPixels($mono['pdf']), 'mono render has no coloured pixel');
        $this->assertGreaterThan(500, $this->colouredPixels($colour['pdf']), 'colour render keeps its colours');
        $this->assertSame($colour['pages'], $mono['pages']);
        $this->assertStringContainsString('High', $this->pdfText($mono['pdf'])); // abnormal flags are still worded, not colour only
    }

    private function colouredPixels(string $pdf): int
    {
        $dir = sys_get_temp_dir().'/mono'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("$dir/a.pdf", $pdf);
        shell_exec('pdftoppm -r 50 '.escapeshellarg("$dir/a.pdf").' '.escapeshellarg("$dir/p"));
        $n = 0;

        foreach (glob("$dir/p-*.ppm") as $f) {
            $raw = (string) file_get_contents($f);
            preg_match('/^P6\s+(\d+)\s+(\d+)\s+255\s/', $raw, $m);
            $px = substr($raw, strlen($m[0]));

            for ($i = 0, $len = strlen($px) - 2; $i < $len; $i += 3) {
                if ($px[$i] !== $px[$i + 1] || $px[$i] !== $px[$i + 2]) {
                    $n++;
                }
            }
            @unlink($f);
        }

        @unlink("$dir/a.pdf");
        @rmdir($dir);

        return $n;
    }
}
