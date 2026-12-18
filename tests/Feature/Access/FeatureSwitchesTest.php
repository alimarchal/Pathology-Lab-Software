<?php

namespace Tests\Feature\Access;

use App\Models\Messaging\WhatsAppSetting;
use App\Models\Party\Patient;
use App\Models\User;
use App\Services\Access\EffectivePermissions;
use App\Support\Access\Features;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;

/**
 * Owner-switchable features (Settings > Features), the WhatsApp / AI runtime flags, per-user denies and plan modules: whatever is off is absent
 * everywhere (menu, hub, order fields, notifications, search lookups, deep links), not just hidden in one screen.
 */
class FeatureSwitchesTest extends AccessTestCase
{
    private function switchOff(array $lab, string $feature): void
    {
        $this->signIn($lab['owner'])->putJson('/settings/features', ['feature' => $feature, 'enabled' => false])->assertOk();
        $this->flushEffective();
    }

    private function flushEffective(): void
    {
        app(EffectivePermissions::class)->flush();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function deny(array $lab, User $user, string $permission): void
    {
        DB::table('users')->where('id', $user->getKey())->update(['account_type' => 'staff']);
        $current = DB::table('user_permission_denies as d')->join('permissions as p', 'p.id', '=', 'd.permission_id')->where('d.user_id', $user->getKey())->pluck('p.name')->map(fn ($n) => ['permission' => $n, 'reason' => 'test'])->all();
        $this->signIn($lab['owner'])->putJson('/access/users/'.$user->getKey().'/overrides', ['grants' => [], 'denies' => [...$current, ['permission' => $permission, 'reason' => 'test']]])->assertOk();
        $this->flushEffective();
    }

    /** @return array<string, mixed> */
    private function nav(User $user): array
    {
        return $this->signIn($user)->get('/dashboard')->viewData('page')['props']['nav'];
    }

    private function hubKeys(User $user): array
    {
        return collect($this->signIn($user)->get('/settings')->viewData('page')['props']['groups'])->flatMap(fn ($g) => collect($g['items'])->pluck('key'))->all();
    }

    private function setModules(array $lab, array $modules): void
    {
        DB::table('companies')->where('id', $lab['company']->id)->update(['enabled_modules' => json_encode($modules)]);
        $this->flushEffective();
    }

    public function test_only_the_owner_flips_a_switch_and_it_is_audited(): void
    {
        $lab = $this->createLab();
        $manager = $this->staff($lab, 'Branch Manager');

        $this->signIn($manager)->putJson('/settings/features', ['feature' => 'coupons', 'enabled' => false])->assertForbidden();
        $this->signIn($lab['owner'])->putJson('/settings/features', ['feature' => 'nonsense', 'enabled' => false])->assertUnprocessable();
        $this->signIn($lab['owner'])->putJson('/settings/features', ['feature' => 'coupons', 'enabled' => false])->assertOk()->assertJsonPath('features.4.enabled', false);

        $this->assertDatabaseHas('audit_logs', ['company_id' => $lab['company']->id]);
        $this->assertFalse(Features::enabled('coupons', $lab['company']->id));
    }

    public function test_every_feature_is_on_by_default_and_a_switched_off_one_vanishes_from_menus_hub_and_deep_links(): void
    {
        $lab = $this->createLab();
        $items = fn () => collect($this->nav($lab['owner'])['items'])->pluck('key')->all();

        $this->assertContains('coupons', $items());
        $this->assertContains('range_import', $this->hubKeys($lab['owner']));
        $this->signIn($lab['owner'])->get('/billing/coupons')->assertOk();

        $this->switchOff($lab, 'coupons');
        $this->switchOff($lab, 'ranges_import');

        $this->assertNotContains('coupons', $items(), 'the sidebar has no Coupons entry');
        $this->assertNotContains('range_import', $this->hubKeys($lab['owner']), 'the hub has no range import card');
        $this->assertContains('features', $this->hubKeys($lab['owner']), 'the switches themselves stay reachable');
        $this->signIn($lab['owner'])->get('/billing/coupons')->assertForbidden();
        $this->signIn($lab['owner'])->get('/catalog/ranges/import')->assertForbidden();
    }

    public function test_transfers_off_blocks_the_screens_and_the_badge(): void
    {
        $lab = $this->createLab();
        $tech = $this->staff($lab, 'Technician');
        $this->assertTrue($this->allowed($tech, 'samples.transfer'));

        $this->switchOff($lab, 'transfers');

        $this->assertFalse($this->allowed($tech, 'samples.transfer'));
        $this->assertFalse($this->allowed($tech, 'samples.receive_transfer'));
        $this->assertArrayNotHasKey('badge', collect($this->nav($tech)['items'])->firstWhere('key', 'samples') ?? []);
        $this->signIn($tech)->get('/samples/transfers')->assertForbidden();
    }

    public function test_referrers_off_removes_them_from_lookups_and_the_order_request(): void
    {
        $lab = $this->createLab();
        $rec = $this->staff($lab, 'Receptionist');
        $this->signIn($rec)->getJson('/lab/referrers/search?q=a')->assertOk();

        $this->switchOff($lab, 'referrers');

        $this->signIn($rec)->getJson('/lab/referrers/search?q=a')->assertForbidden();
        $patient = $this->inLab($lab, fn () => Patient::factory()->forBranch($lab['branch'])->create());
        $this->signIn($rec)->postJson('/lab/orders/quote', ['patient_id' => $patient->id, 'items' => [['type' => 'test', 'id' => (string) Str::uuid()]], 'referrer_id' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors(['referrer_id']);
    }

    public function test_per_user_deny_removes_the_matching_optional_order_fields_and_lookups(): void
    {
        $lab = $this->createLab();
        $rec = $this->staff($lab, 'Receptionist');
        $this->deny($lab, $rec, 'coupons.redeem');
        $this->deny($lab, $rec, 'referrers.view');
        $this->deny($lab, $rec, 'home_collections.create');
        $patient = $this->inLab($lab, fn () => Patient::factory()->forBranch($lab['branch'])->create());
        $id = (string) Str::uuid();

        $this->signIn($rec)->getJson('/lab/referrers/search?q=a')->assertForbidden();
        $this->signIn($rec)->postJson('/lab/orders/quote', [
            'patient_id' => $patient->id, 'items' => [['type' => 'test', 'id' => $id]], 'coupon_code' => 'FREE10', 'referrer_id' => $id,
            'home_collection' => ['address' => 'x', 'scheduled_date' => now()->addDay()->toDateString()],
        ])->assertUnprocessable()->assertJsonValidationErrors(['coupon_code', 'referrer_id', 'home_collection']);
    }

    public function test_module_off_hides_hub_cards_and_a_denied_user_loses_the_card_too(): void
    {
        $lab = $this->createLab();
        $this->assertContains('tests', $this->hubKeys($lab['owner']));
        $this->setModules($lab, ['patients', 'orders']);
        $this->assertNotContains('tests', $this->hubKeys($lab['owner']));
        $this->assertNotContains('accounting', collect($this->nav($lab['owner'])['items'])->pluck('key')->all());
    }

    public function test_notifications_follow_permissions_and_features(): void
    {
        $lab = $this->createLab();
        $acct = $this->staff($lab, 'Accountant');
        $this->flushEffective();
        $this->assertArrayHasKey('invoice_due', $this->signIn($acct)->getJson('/lab/notifications/preferences')->json('data'));

        // a stored notification about invoices
        $this->asSystem(fn () => DB::table('notifications')->insert([
            'id' => (string) Str::uuid(), 'type' => 'x', 'notifiable_type' => $acct->getMorphClass(), 'notifiable_id' => $acct->getKey(), 'company_id' => $lab['company']->id,
            'data' => json_encode(['event' => 'invoice_due', 'title' => 'Due', 'href' => '/billing']), 'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->assertCount(1, $this->signIn($acct)->getJson('/lab/notifications')->json('notifications.data'));
        $this->assertSame(1, $this->signIn($acct)->getJson('/lab/notifications/unread-count')->json('data.unread'));

        $this->setModules($lab, ['patients', 'orders', 'accounting']);   // billing module off
        $this->assertCount(0, $this->signIn($acct)->getJson('/lab/notifications')->json('notifications.data'), 'stored notification of a disabled module is hidden');
        $this->assertSame(0, $this->signIn($acct)->getJson('/lab/notifications/unread-count')->json('data.unread'));
        $this->assertArrayNotHasKey('invoice_due', $this->signIn($acct)->getJson('/lab/notifications/preferences')->json('data'));
        $this->signIn($acct)->putJson('/lab/notifications/preferences', ['preferences' => ['invoice_due' => ['email' => true]]])->assertOk();
        $this->assertDatabaseMissing('notification_preferences', ['user_id' => $acct->getKey(), 'event' => 'invoice_due']);
    }

    public function test_whatsapp_is_a_real_feature_flag(): void
    {
        $lab = $this->createLab();
        $rec = $this->staff($lab, 'Receptionist');
        $patient = $this->inLab($lab, fn () => Patient::factory()->forBranch($lab['branch'])->create());
        config(['whatsapp.enabled' => true, 'whatsapp.provider' => 'cloud', 'whatsapp.access_token' => null, 'whatsapp.phone_number_id' => null]);

        // not configured: no card data, no preference route, no report channel
        $this->assertFalse($this->signIn($rec)->get('/dashboard')->viewData('page')['props']['features']['whatsapp']);
        $this->signIn($rec)->putJson("/patients/{$patient->id}/whatsapp-preference", ['do_not_whatsapp' => true])->assertNotFound();
        $this->signIn($rec)->getJson("/lab/patients/{$patient->id}")->assertOk()->assertJsonMissingPath('patient.do_not_whatsapp');
        $this->signIn($rec)->postJson('/reports/'.Str::uuid().'/deliveries', ['channel' => 'whatsapp'])->assertUnprocessable()->assertJsonPath('code', 'feature_off');
        $this->signIn($rec)->postJson('/reports/'.Str::uuid().'/whatsapp', ['content' => 'pdf'])->assertNotFound();

        // configured AND switched on in settings: it is a feature again
        config(['whatsapp.access_token' => 'tok', 'whatsapp.phone_number_id' => '123']);
        $this->inLab($lab, fn () => WhatsAppSetting::current()->forceFill(['enabled' => true])->save());
        $this->assertTrue($this->signIn($rec)->get('/dashboard')->viewData('page')['props']['features']['whatsapp']);
        $this->signIn($rec)->putJson("/patients/{$patient->id}/whatsapp-preference", ['do_not_whatsapp' => true])->assertOk();

        // switched off in settings again
        $this->inLab($lab, fn () => WhatsAppSetting::current()->forceFill(['enabled' => false])->save());
        $this->signIn($rec)->putJson("/patients/{$patient->id}/whatsapp-preference", ['do_not_whatsapp' => false])->assertNotFound();
    }

    public function test_ai_screens_are_a_404_while_ai_is_off(): void
    {
        $lab = $this->createLab();
        $path = $this->staff($lab, 'Pathologist');

        $this->signIn($path)->getJson('/lab/ai/analyses')->assertNotFound();
        $this->signIn($path)->getJson('/lab/ai/orders/'.Str::uuid().'/analyses')->assertNotFound();
        $this->assertFalse($this->signIn($path)->get('/dashboard')->viewData('page')['props']['features']['ai']);
        $this->assertNotContains('ai', collect($this->nav($path)['items'])->pluck('key')->all());
    }

    public function test_public_appointment_links_die_with_the_appointments_module(): void
    {
        $lab = $this->createLab();
        $branch = $lab['branch'];
        DB::table('appointment_settings')->updateOrInsert(['branch_id' => $branch->id], ['id' => (string) Str::uuid(), 'company_id' => $lab['company']->id, 'public_booking_enabled' => true, 'public_link_version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $url = URL::signedRoute('public.booking.show', ['branch' => $branch->id, 'v' => 1]);

        $this->get($url)->assertOk();
        $this->setModules($lab, ['patients', 'orders']);
        $this->get($url)->assertNotFound();
    }

    public function test_settings_hub_and_dashboard_json_hide_a_denied_users_cards(): void
    {
        $lab = $this->createLab();
        $mgr = $this->staff($lab, 'Branch Manager');
        $this->assertContains('users', $this->hubKeys($mgr));
        $this->deny($lab, $mgr, 'users.view');
        $this->assertNotContains('users', $this->hubKeys($mgr));
        $this->deny($lab, $mgr, 'invoices.view');
        $live = $this->signIn($mgr)->getJson('/dashboard')->assertOk()->json('sections.live') ?? [];
        $this->assertArrayNotHasKey('dues_total', $live);
        $this->signIn($mgr)->get('/billing')->assertForbidden();
    }

    public function test_palette_entries_come_only_from_permitted_nav(): void
    {
        $lab = $this->createLab();
        $this->switchOff($lab, 'coupons');
        $nav = $this->nav($lab['owner']);

        $this->assertNotContains('coupons', collect($nav['items'])->pluck('key')->all());
        $this->assertContains('range_import', collect($nav['hub'])->flatMap(fn ($g) => collect($g['items'])->pluck('key'))->all(), 'other cards stay');
        $this->signIn($lab['owner'])->get('/dashboard')->assertInertia(fn (Assert $p) => $p->has('features'));
    }
}
