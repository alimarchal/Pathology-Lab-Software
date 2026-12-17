<?php

namespace Tests\Feature\Platform;

use App\Models\Catalog\ReportTemplate;
use App\Models\Platform\BrandingProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AssertsPostgresRejects;
use Tests\TestCase;

class BrandingProfileTest extends TestCase
{
    use AssertsPostgresRejects, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->createLab('Brand Lab');
    }

    public function test_onboarding_creates_a_default_company_profile(): void
    {
        $this->actingAs($this->lab['owner']);
        $profile = BrandingProfile::effective();

        $this->assertNotNull($profile);
        $this->assertNull($profile->branch_id);
        $this->assertSame('full', $profile->letterhead_mode);
        $this->assertSame('#0B5FA5', $profile->accent_color);
        $this->assertStringStartsWith('Brand Lab', $profile->header_blocks['left'][0]);
    }

    public function test_branch_override_wins_and_other_branches_fall_back_to_the_company_profile(): void
    {
        $north = $this->asSystem(fn () => $this->lab['company']->branches()->create(['code' => 'N', 'name' => 'North']));
        $south = $this->asSystem(fn () => $this->lab['company']->branches()->create(['code' => 'S', 'name' => 'South']));
        $this->asSystem(fn () => BrandingProfile::factory()->state(['company_id' => $this->lab['company']->id, 'branch_id' => $north->id])->create(['name' => 'North look', 'letterhead_mode' => 'blank_preprinted', 'watermark_text' => 'COPY']));

        $this->actingAs($this->lab['owner']);
        $this->assertSame('North look', BrandingProfile::effective($north->id)->name);
        $this->assertSame('blank_preprinted', BrandingProfile::effective($north->id)->letterhead_mode);
        $this->assertNull(BrandingProfile::effective($south->id)->branch_id);
    }

    public function test_one_live_profile_per_scope_and_value_ranges_are_enforced(): void
    {
        $make = fn (array $a = []) => $this->asSystem(fn () => BrandingProfile::factory()->state(['company_id' => $this->lab['company']->id])->create($a));

        $this->assertPgRejects(fn () => $make(), 'branding_profiles_scope_uq'); // onboarding already made the company one
        $north = $this->asSystem(fn () => $this->lab['company']->branches()->create(['code' => 'N', 'name' => 'North']));
        $mk = fn (array $a) => $this->asSystem(fn () => BrandingProfile::factory()->state(['company_id' => $this->lab['company']->id, 'branch_id' => $north->id])->create($a));

        $this->assertPgRejects(fn () => $mk(['accent_color' => 'blue']), 'branding_profiles_accent_color_check');
        $this->assertPgRejects(fn () => $mk(['letterhead_mode' => 'weird']), 'branding_profiles_letterhead_mode_check');
        $this->assertPgRejects(fn () => $mk(['base_font_size' => 30]), 'branding_profiles_base_font_size_check');
        $this->assertPgRejects(fn () => $mk(['watermark_opacity' => 2]), 'branding_profiles_watermark_opacity_check');
        $this->assertPgRejects(fn () => $mk(['header_mode' => 'image']), 'branding_profiles_check'); // image header needs an image
        $this->assertPgRejects(fn () => $mk(['font_family' => 'comic_sans']), 'branding_profiles_font_family_check');

        $ok = $mk(['name' => 'ok', 'header_mode' => 'image', 'header_image_path' => 'branding/h.png', 'font_family' => 'urdu_nastaliq']);
        $this->assertSame('urdu_nastaliq', $ok->fresh()->font_family);
    }

    public function test_page_layouts_can_point_at_a_branding_profile_and_profiles_are_tenant_scoped(): void
    {
        $this->actingAs($this->lab['owner']);
        $profile = BrandingProfile::effective();
        $layout = $this->asSystem(fn () => tap((new ReportTemplate)->forceFill(['company_id' => $this->lab['company']->id, 'name' => 'Histopathology A4', 'branding_profile_id' => $profile->id, 'report_kind' => 'narrative']), fn ($m) => $m->save()));

        $this->assertSame($profile->id, $layout->fresh()->brandingProfile->id);
        $this->assertSame('narrative', $layout->fresh()->report_kind);

        $other = $this->createLab('Other');
        $this->actingAs($other['owner']);
        $this->assertNotSame($profile->id, BrandingProfile::effective()->id);
        $this->assertSame(1, BrandingProfile::query()->count());

        // composite FK: another company's layout cannot borrow this company's profile
        $this->assertPgRejects(fn () => $this->asSystem(fn () => (new ReportTemplate)->forceFill(['company_id' => $other['company']->id, 'name' => 'Bad', 'branding_profile_id' => $profile->id])->save()), 'violates foreign key');
    }
}
