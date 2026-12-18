<?php

namespace Tests\Feature\Access;

use App\Services\Access\EffectivePermissions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;

/** The Settings hub and the dashboard must honour plan modules and per-user denies, not just the raw role list. */
class DisabledFeaturesStayHiddenTest extends AccessTestCase
{
    private function setModules(array $lab, array $modules): void
    {
        DB::table('companies')->where('id', $lab['company']->id)->update(['enabled_modules' => json_encode($modules)]);
        app(EffectivePermissions::class)->flush();
    }

    public function test_settings_hub_hides_cards_of_modules_outside_the_plan(): void
    {
        $lab = $this->createLab();
        $keys = fn () => $this->actingAs($lab['owner'])->get('/settings')->original->getData()['page']['props']['groups'];
        $items = fn (array $groups) => collect($groups)->flatMap(fn ($g) => collect($g['items'])->pluck('key'))->all();

        $this->assertContains('tests', $items($keys()), 'catalog card is visible while the catalog module is on');

        $this->setModules($lab, ['patients', 'orders']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertNotContains('tests', $items($keys()), 'catalog card must vanish when its module is off');
    }

    public function test_dashboard_does_not_build_sections_for_denied_or_disabled_features(): void
    {
        $lab = $this->createLab();
        $live = fn () => $this->actingAs($lab['owner'])->getJson('/dashboard')->assertOk()->json('sections.live') ?? [];

        $this->assertArrayHasKey('dues_total', $live(), 'dues counter exists while billing is on');

        $this->setModules($lab, ['patients', 'orders']);

        $this->assertArrayNotHasKey('dues_total', $live(), 'dues counter must not be computed once billing is off');
    }

    public function test_dashboard_page_props_follow_the_same_rule(): void
    {
        $lab = $this->createLab();
        $this->setModules($lab, ['patients', 'orders']);

        $this->actingAs($lab['owner'])->get('/dashboard')->assertInertia(fn (Assert $p) => $p->missing('stats.sections.live.dues_total'));
    }
}
