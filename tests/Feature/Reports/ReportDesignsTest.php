<?php

namespace Tests\Feature\Reports;

use App\Models\Platform\BrandingProfile;
use App\Services\Reports\BrandingResolver;
use App\Services\Reports\ReportDesigns;
use App\Services\Reports\ReportRenderer;
use App\Services\Reports\SampleReports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** Ready-made report templates: each prints everything the lab filled in, on every page, and the original look stays the default. */
class ReportDesignsTest extends TestCase
{
    use BuildsReportFixtures, RefreshDatabase;

    public function test_every_template_prints_all_of_a_full_letterhead_and_footer_on_every_page(): void
    {
        foreach (array_keys(ReportDesigns::ALL) as $id) {
            $out = app(ReportRenderer::class)->render(SampleReports::make('long'), SampleReports::fullStyle(['design' => $id]));
            $text = (string) preg_replace('/\s+/u', ' ', $this->pdfText($out['pdf']));

            foreach (['Mehrgarh Clinical Laboratories', '042-000 000 000', 'info@mehrgarh-labs.example', 'www.mehrgarh-labs.example', 'Rawalpindi 051-0000005', 'R-00000', 'ISO 15189:2022', 'Report No:'] as $needle) {
                $this->assertSame($out['pages'], substr_count($text, $needle), "{$id}: '{$needle}' on every page");
            }
            $this->assertStringContainsString("Page {$out['pages']} of {$out['pages']}", $text, $id);
            $this->assertSame(1, substr_count($text, 'Scan to verify'), $id);
            $this->assertSame(1, substr_count($text, 'Patient ID') + substr_count($text, 'PID') > 0 ? 1 : 0, $id);
        }
    }

    public function test_a_cbc_stays_on_one_page_and_almost_empty_letterheads_and_mono_work(): void
    {
        foreach (array_keys(ReportDesigns::ALL) as $id) {
            $this->assertSame(1, app(ReportRenderer::class)->render(SampleReports::make('cbc'), SampleReports::fullStyle(['design' => $id]))['pages'], $id);
            $bare = SampleReports::style(['design' => $id, 'lab_name' => 'City Lab', 'tagline' => '', 'header_left' => [], 'header_right' => [], 'accreditation' => '', 'footer_cta' => '', 'branch_line' => '', 'logo' => null]);
            $this->assertStringContainsString('City Lab', $this->pdfText(app(ReportRenderer::class)->render(SampleReports::make('cbc'), BrandingResolver::mono($bare))['pdf']), $id);
        }
    }

    public function test_the_lab_chooses_the_default_template_and_nothing_else_changes(): void
    {
        $lab = $this->createLab('Design Lab');
        $p = $this->inLab($lab, fn () => BrandingProfile::query()->whereNull('branch_id')->first() ?? tap(new BrandingProfile(['name' => 'Default']))->save());
        $style = fn () => $this->inLab($lab, fn () => app(BrandingResolver::class)->resolve($p->refresh(), ['name' => 'Design Lab', 'phone' => '042-1']));
        $this->assertSame('standard', $style()['design']);

        $this->actingAs($lab['owner'])->patchJson("/branding/profiles/{$p->id}", ['design' => 'elegant'])->assertOk()->assertJsonPath('data.design', 'elegant');
        $this->assertSame(['elegant', 'Design Lab', ['Tel: 042-1']], [$style()['design'], $style()['lab_name'], $style()['header_right']]);
        $this->patchJson("/branding/profiles/{$p->id}", ['design' => 'comic'])->assertStatus(422);
        $this->get("/branding/profiles/{$p->id}/preview?design=boxed")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // pre-printed paper already carries the lab's own letterhead: no template on top of it
        $this->patchJson("/branding/profiles/{$p->id}", ['letterhead_mode' => 'blank_preprinted'])->assertOk();
        $this->assertSame('standard', $style()['design']);
    }
}
