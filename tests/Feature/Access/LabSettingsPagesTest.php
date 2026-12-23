<?php

namespace Tests\Feature\Access;

use Illuminate\Support\Facades\DB;

/** Settings > General and Settings > Printing: stored company-wide, audited once, validated, and only for settings.update. */
class LabSettingsPagesTest extends AccessTestCase
{
    public function test_general_saves_the_lab_profile_and_the_counter_rules(): void
    {
        $lab = $this->createLab('General Lab');
        $other = $this->createLab('Other Lab');
        $this->signIn($lab['owner'])->get('/settings/general')->assertOk();

        $this->putJson('/settings/general', ['profile' => ['name' => 'New Name Lab', 'phone' => '051-1234567'], 'edit_hours' => 48, 'home_collection_charge' => '350', 'require_sample_collected' => true])
            ->assertOk()->assertJsonPath('data.profile.name', 'New Name Lab')->assertJsonPath('data.settings.edit_hours', 48)->assertJsonPath('data.settings.home_collection_charge', '350.00')->assertJsonPath('data.settings.require_sample_collected', true);

        $this->assertSame('New Name Lab', DB::table('companies')->where('id', $lab['company']->id)->value('name'));
        $this->assertSame($other['company']->name, DB::table('companies')->where('id', $other['company']->id)->value('name'));
        $this->assertSame(0, DB::table('settings')->where('company_id', $other['company']->id)->whereIn('key', ['orders.edit_hours', 'home_collection.charge'])->count());
        $this->assertSame(0, DB::table('settings')->where('company_id', $lab['company']->id)->whereNotNull('branch_id')->count(), 'company-wide, whatever branch is open');
        $this->assertSame(1, DB::table('audit_logs')->where('company_id', $lab['company']->id)->where('new_values->action', 'general_settings_changed')->count());

        $this->putJson('/settings/general', ['profile' => ['name' => '']])->assertStatus(422);
        $this->putJson('/settings/general', ['edit_hours' => -1])->assertStatus(422);
        $this->putJson('/settings/general', ['profile' => ['is_active' => false]])->assertStatus(422);
    }

    public function test_printing_saves_paper_direction_roll_and_colour(): void
    {
        $lab = $this->createLab('Printing Lab');
        $this->signIn($lab['owner'])->get('/settings/printing')->assertOk();
        $this->getJson('/settings/printing')->assertJsonPath('settings.format', 'a4')->assertJsonPath('settings.orientation', 'portrait')->assertJsonPath('settings.thermal_width', 80);

        $this->putJson('/settings/printing', ['format' => 'a5', 'orientation' => 'landscape', 'thermal_width' => 58, 'colour_mode' => 'mono'])->assertOk()->assertJsonPath('data.settings.thermal_width', 58);
        $this->getJson('/print/options?kind=invoice')->assertJsonPath('format', 'a5')->assertJsonPath('orientation', 'landscape')->assertJsonPath('colour_mode', 'mono');

        $this->putJson('/settings/printing', ['format' => 'letter'])->assertStatus(422);
        $this->putJson('/settings/printing', ['thermal_width' => 70])->assertStatus(422);
    }

    public function test_without_settings_update_the_pages_are_closed(): void
    {
        $lab = $this->createLab('Closed Lab');
        $reception = $this->staff($lab, 'Receptionist');

        foreach (['general', 'printing'] as $page) {
            $this->signIn($reception)->get("/settings/{$page}")->assertForbidden();
            $this->putJson("/settings/{$page}", [])->assertForbidden();
        }
    }
}
