<?php

namespace Tests\Feature\Insurance;

use App\Services\Access\EffectivePermissions;
use App\Services\Insurance\InsuranceSettings;
use App\Support\Access\NavBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsInsuranceWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** The owner's switch: off by default (a small lab sees nothing), on per company, gated by plan, data survives switching off. */
class InsuranceModuleSwitchTest extends TestCase
{
    use BuildsAccountingWorld, BuildsInsuranceWorld, BuildsLabFixtures, RefreshDatabase;

    public function test_a_new_lab_has_insurance_off_and_sees_nothing_of_it(): void
    {
        $lab = $this->bootInsurance(enabled: false);

        $nav = app(NavBuilder::class)->forUser($lab['owner']);
        $this->assertSame([], array_values(array_filter($nav['items'], fn ($i) => $i['group'] === 'insurance')), 'no insurance entry in the sidebar');
        $this->assertNotContains('insurance', $nav['modules']);

        foreach (['/insurance', '/insurance/insurers', '/insurance/claims', '/insurance/preauths', '/insurance/remittances', '/insurance/reports', '/insurance/submissions'] as $url) {
            $this->as($lab['owner'])->getJson($url)->assertNotFound();
        }
        $this->assertFalse($this->may($lab['owner'], 'claims.create'), 'the permissions do not exist while the switch is off');
    }

    public function test_the_settings_page_is_reachable_while_off_and_the_owner_can_turn_it_on_and_off(): void
    {
        $lab = $this->bootInsurance(enabled: false);

        $this->as($lab['owner'])->getJson('/settings/insurance')->assertOk()->assertJsonPath('settings.enabled', false)->assertJsonPath('settings.plan_allows', true);
        $this->as($lab['owner'])->putJson('/settings/insurance', ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);

        $this->as($lab['owner'])->getJson('/insurance')->assertOk();
        $nav = app(NavBuilder::class)->forUser($lab['owner']->fresh());
        $this->assertNotEmpty(array_filter($nav['items'], fn ($i) => $i['group'] === 'insurance'));

        $this->as($lab['owner'])->putJson('/settings/insurance', ['enabled' => false])->assertOk();
        $this->as($lab['owner'])->getJson('/insurance')->assertNotFound();
    }

    public function test_only_someone_with_settings_update_can_flip_the_switch(): void
    {
        $lab = $this->bootInsurance(enabled: false);

        $this->as($lab['reception'])->putJson('/settings/insurance', ['enabled' => true])->assertForbidden();
        $this->assertFalse(InsuranceSettings::switchedOn($lab['company']->id));
    }

    public function test_the_platform_plan_can_exclude_the_module_and_the_owner_cannot_override_it(): void
    {
        $lab = $this->bootInsurance(enabled: false);
        DB::table('companies')->where('id', $lab['company']->id)->update(['enabled_modules' => json_encode(['billing'])]);
        app(EffectivePermissions::class)->flush();

        $this->as($lab['owner'])->putJson('/settings/insurance', ['enabled' => true])->assertForbidden()->assertJsonPath('reason', 'plan_excludes_insurance');
        $this->assertFalse(InsuranceSettings::enabled($lab['company']->id));

        DB::table('companies')->where('id', $lab['company']->id)->update(['enabled_modules' => json_encode(['billing', 'insurance'])]);
        app(EffectivePermissions::class)->flush();
        $this->as($lab['owner'])->putJson('/settings/insurance', ['enabled' => true])->assertOk();
        $this->as($lab['owner'])->getJson('/insurance')->assertOk();

        // the platform takes it back out of the plan: the owner's switch stays on but the module is gone
        DB::table('companies')->where('id', $lab['company']->id)->update(['enabled_modules' => json_encode(['billing'])]);
        app(EffectivePermissions::class)->flush();
        $this->as($lab['owner'])->getJson('/insurance')->assertNotFound();
    }

    public function test_the_order_endpoint_refuses_insurance_while_the_module_is_off(): void
    {
        $lab = $this->bootInsurance();
        $patient = $this->patient($lab);
        $panel = $this->panel($lab);
        $cov = $this->coverage($lab, $patient, $panel);
        $this->switchInsurance($lab, false);

        $this->as($lab['reception'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'items' => [$this->testItem($lab, 'hb')], 'insurance' => ['patient_coverage_id' => $cov]])
            ->assertForbidden()->assertJsonPath('reason', 'insurance_disabled');
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_switching_off_keeps_every_record_and_switching_on_again_brings_it_back(): void
    {
        $lab = $this->bootInsurance();
        $patient = $this->patient($lab);
        $cov = $this->coverage($lab, $patient, $this->panel($lab, ['panel' => ['copay_type' => 'percent', 'copay_value' => 20]]));
        $this->openShift($lab);
        $order = $this->insuredOrder($lab, $patient, $cov, [$this->testItem($lab, 'lip')]);

        $this->switchInsurance($lab, false);
        $this->assertSame(1, DB::table('claims')->count(), 'the claim is still there');
        $this->assertSame('720.00', $this->insurerShare($order['invoice']['id']));
        $this->as($lab['accountant'])->getJson('/insurance/claims')->assertNotFound();

        $this->switchInsurance($lab, true);
        $this->as($lab['accountant'])->getJson('/insurance/claims')->assertOk()->assertJsonCount(1, 'claims.data');
    }

    public function test_turning_on_seeds_the_denial_reason_list_once(): void
    {
        $lab = $this->bootInsurance();
        $n = DB::table('denial_reasons')->where('company_id', $lab['company']->id)->count();
        $this->assertGreaterThanOrEqual(10, $n);
        $this->assertSame(0, DB::table('insurers')->where('company_id', $lab['company']->id)->count(), 'no insurer or price is invented for a real lab');

        $this->switchInsurance($lab, false);
        $this->switchInsurance($lab, true);
        $this->assertSame($n, DB::table('denial_reasons')->where('company_id', $lab['company']->id)->count());
        $this->assertTrue(InsuranceSettings::switchedOn($lab['company']->id));
    }
}
