<?php

namespace Tests\Feature\Analyzer;

use App\Models\Inventory\Instrument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAnalyzerWorld;
use Tests\TestCase;

/** Addendum 27 (2): generic, editable analyzer-family profiles, never a claim of certified compatibility. */
class AnalyzerProfilesTest extends TestCase
{
    use BuildsAnalyzerWorld, RefreshDatabase;

    private function profiles(): array
    {
        return $this->as($this->lab['owner'])->getJson('/admin/api/instruments/profiles')->assertOk()->json('data');
    }

    public function test_every_family_is_seeded_generic_and_labelled_verify_against_the_interface_spec(): void
    {
        $this->bootAnalyzer();
        $rows = $this->profiles();
        $families = array_unique(array_column($rows, 'family'));
        foreach (['haematology_3part', 'haematology_5part', 'biochemistry', 'immunoassay', 'electrolyte', 'urine_strip', 'urine_sediment', 'coagulation', 'blood_gas'] as $f) {
            $this->assertContains($f, $families);
        }
        foreach ($rows as $p) {
            $this->assertStringContainsString("verify against your analyzer's interface spec", mb_strtolower($p['verify_note']), $p['code']);
            $this->assertStringNotContainsStringIgnoringCase('certified', (string) $p['description'], $p['code'].' must not claim certification');
            $this->assertGreaterThan(0, $p['maps_count'], $p['code']);
        }
        $this->assertCount(count($rows), $this->profiles(), 'seeding is idempotent');
    }

    public function test_applying_a_profile_maps_the_codes_that_exist_in_the_catalog_and_reports_the_rest(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $new = $this->asSystem(fn () => Instrument::factory()->state(['company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'department_id' => $this->lab['hem']->id])
            ->create(['interface_type' => 'hl7', 'analyzer_mode' => 'manual_only', 'api_key_id' => 'ak_prof', 'api_secret' => 's3cret-s3cret']));
        $p = collect($this->profiles())->firstWhere('code', 'HAEM-5PART');

        $r = $this->as($this->lab['owner'])->postJson("/admin/api/instruments/{$new->id}/apply-profile", ['profile_id' => $p['id']])->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(2, $r['mapped']);
        $this->assertNotEmpty($r['missing'], 'codes the lab does not have are listed, not invented');
        $this->assertSame($p['id'], $this->asSystem(fn () => DB::table('instruments')->where('id', $new->id)->value('profile_id')));
        $codes = $this->asSystem(fn () => DB::table('analyzer_test_maps')->where('instrument_id', $new->id)->pluck('analyzer_code')->all());
        $this->assertNotEmpty($codes);

        $again = $this->as($this->lab['owner'])->postJson("/admin/api/instruments/{$new->id}/apply-profile", ['profile_id' => $p['id']])->assertOk()->json('data');
        $this->assertSame(0, $again['mapped']);
        $this->assertSame(count($codes), $again['kept']);
    }

    public function test_a_lab_can_edit_copy_and_delete_profiles_and_their_codes(): void
    {
        $this->bootAnalyzer();
        $owner = $this->lab['owner'];
        $p = collect($this->profiles())->firstWhere('code', 'BIOCHEM-GENERIC');

        $copy = $this->as($owner)->postJson('/admin/api/instruments/profiles', ['code' => 'MY-BIO', 'name' => 'My chemistry analyzer', 'family' => 'biochemistry', 'protocol' => 'astm', 'copy_from' => $p['id']])->assertCreated()->json('data.id');
        $detail = $this->as($owner)->getJson("/admin/api/instruments/profiles/{$copy}")->assertOk()->json('data');
        $this->assertSame($p['maps_count'], count($detail['maps']));
        $this->assertFalse($detail['is_system']);

        $this->as($owner)->postJson("/admin/api/instruments/profiles/{$copy}/maps", ['analyzer_code' => 'XGLU', 'parameter_code' => 'GLU', 'multiplier' => 0.0555])->assertCreated();
        $this->as($owner)->postJson("/admin/api/instruments/profiles/{$copy}/maps", ['analyzer_code' => 'XGLU', 'parameter_code' => 'GLU'])->assertStatus(422);
        $resp = $this->as($owner)->getJson("/admin/api/instruments/profiles/{$copy}")->assertOk();
        $map = $resp->json('data.maps');
        $id = (collect($map)->firstWhere('analyzer_code', 'XGLU') ?? $this->fail(json_encode(array_slice($map, -3))))['id'];
        $this->as($owner)->patchJson("/admin/api/instruments/profile-maps/{$id}", ['multiplier' => 0.06])->assertOk();
        $this->as($owner)->deleteJson("/admin/api/instruments/profile-maps/{$id}")->assertOk();
        $this->as($owner)->patchJson("/admin/api/instruments/profiles/{$copy}", ['name' => 'Renamed'])->assertOk();
        $this->as($owner)->postJson('/admin/api/instruments/profiles', ['code' => 'BAD', 'name' => 'x', 'family' => 'nonsense', 'protocol' => 'hl7'])->assertStatus(422);
        $this->as($owner)->deleteJson("/admin/api/instruments/profiles/{$copy}")->assertOk();
        $this->assertNotContains($copy, array_column($this->profiles(), 'id'));
    }

    public function test_profiles_are_per_company_and_need_the_manage_permission(): void
    {
        $this->bootAnalyzer();
        $mine = collect($this->profiles())->firstWhere('code', 'HAEM-3PART');
        $other = $this->bootLab('Neighbour Lab');
        $this->as($other['owner'])->getJson("/admin/api/instruments/profiles/{$mine['id']}")->assertNotFound();
        $this->as($other['owner'])->deleteJson("/admin/api/instruments/profiles/{$mine['id']}")->assertNotFound();
        $this->as($other['owner'])->postJson("/admin/api/instruments/{$this->instrument->id}/apply-profile", ['profile_id' => $mine['id']])->assertNotFound();
        $this->assertNotContains($mine['id'], array_column($this->as($other['owner'])->getJson('/admin/api/instruments/profiles')->json('data'), 'id'));
        $this->as($this->lab['reception'])->postJson('/admin/api/instruments/profiles', ['code' => 'ZZ', 'name' => 'x', 'family' => 'biochemistry', 'protocol' => 'hl7'])->assertForbidden();
    }
}
