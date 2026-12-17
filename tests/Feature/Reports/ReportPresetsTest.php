<?php

namespace Tests\Feature\Reports;

use App\Models\Platform\BrandingProfile;
use App\Services\Reports\BrandingResolver;
use App\Services\Reports\Pdf\HeaderFit;
use App\Services\Reports\ReportRenderer;
use App\Services\Reports\SampleReports;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** Layout presets (Classic / Modern / Compact): every document type renders on every preset, signatures are never orphaned, pre-printed CBC is one page. */
class ReportPresetsTest extends TestCase
{
    use BuildsReportFixtures;

    /** @return array<string, array{0: string, 1: string}> */
    public static function combos(): array
    {
        $out = [];

        foreach (BrandingProfile::PRESETS as $preset) {
            foreach (SampleReports::kinds() as $kind) {
                $out["$preset/$kind"] = [$preset, $kind];
            }
        }

        return $out;
    }

    #[DataProvider('combos')]
    public function test_every_document_type_renders_on_every_preset_without_an_orphaned_signature_block(string $preset, string $kind): void
    {
        $doc = SampleReports::make($kind, [], false, $kind === 'cbc');
        $out = app(ReportRenderer::class)->render($doc, SampleReports::style(['preset' => $preset]));

        $this->assertStringStartsWith('%PDF', $out['pdf']);
        $pages = explode("\f", rtrim($this->pdfText($out['pdf']), "\f"));
        $this->assertCount($out['pages'], $pages);
        $this->assertStringContainsString('End of Report', implode("\n", $pages));

        $last = $pages[count($pages) - 1];
        $before = explode('End of Report', $last)[0];
        $content = array_filter(array_map('trim', explode("\n", $before)), fn ($l) => $l !== '' && ! preg_match('/Scan to verify|Sample Diagnostic|Ayesha|Bilal|Report MAIN/', $l));
        $this->assertGreaterThanOrEqual(2, count($content), "the last page of $preset/$kind carries only the signature block");
    }

    public function test_repeat_visit_shows_previous_values_with_dates_next_to_the_new_ones_on_every_preset(): void
    {
        foreach (BrandingProfile::PRESETS as $preset) {
            $doc = SampleReports::make('cbc', [], true);
            $text = $this->pdfText(app(ReportRenderer::class)->render($doc, SampleReports::style(['preset' => $preset, 'show_trend' => true]))['pdf']);
            $this->assertStringContainsString('Previous', $text, $preset);
            $this->assertMatchesRegularExpression('/10\.9.*\d{2}-[A-Z][a-z]{2}-\d{2}/', $text, $preset);
        }
    }

    public function test_preprinted_cbc_fits_one_page_on_every_preset_and_long_units_do_not_collide(): void
    {
        foreach (BrandingProfile::PRESETS as $preset) {
            $pre = app(ReportRenderer::class)->render(SampleReports::make('cbc'), SampleReports::style(['preset' => $preset, 'letterhead_mode' => 'blank_preprinted', 'reserved_top_mm' => 40, 'reserved_bottom_mm' => 25]));
            $this->assertSame(1, $pre['pages'], "pre-printed CBC on $preset");

            $semen = $this->pdfText(app(ReportRenderer::class)->render(SampleReports::make('semen'), SampleReports::style(['preset' => $preset]))['pdf']);
            $this->assertMatchesRegularExpression('/million\/\s*\S*\s*ejaculate|million\/ejaculate/', $semen);
            $this->assertDoesNotMatchRegularExpression('/\S+million\/ejaculate/', preg_replace('/\s+/', ' ', $semen) ?? '', 'unit glued to the previous column');
        }
    }

    public function test_the_preset_comes_from_the_profile_and_a_template_kind_overrides_it(): void
    {
        $r = app(BrandingResolver::class);
        $p = new BrandingProfile(['layout_preset' => 'modern']);
        $lab = ['name' => 'X Lab'];

        $this->assertSame('classic', $r->resolve(null, $lab)['preset']);
        $this->assertSame('modern', $r->resolve($p, $lab)['preset']);
        $this->assertSame('compact', $r->resolve($p, $lab, ['kind' => 'compact'])['preset']);
        $this->assertSame('modern', $r->resolve($p, $lab, ['kind' => 'nonsense'])['preset']);
        $this->assertSame('compact', $r->resolve($p, $lab, ['kind' => 'compact'])['letterhead_mode'], 'compact uses the slim running header');
    }

    public function test_a_very_long_lab_name_wraps_inside_the_reserved_header(): void
    {
        $style = SampleReports::style(['lab_name' => 'Al-Shifa International Diagnostic and Research Laboratory (Private) Limited']);
        $fit = HeaderFit::name($style, null);
        $this->assertSame(2, $fit['lines']);
        $this->assertLessThanOrEqual(14.0, $fit['size']);
        $out = app(ReportRenderer::class)->render(SampleReports::make('lft'), $style);
        $this->assertSame(1, $out['pages']);

        $short = HeaderFit::name(SampleReports::style(), null);
        $this->assertSame(1, $short['lines']);
    }
}
