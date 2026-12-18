<?php

namespace Tests\Feature\Access;

use App\Models\Party\Patient;
use App\Models\User;
use App\Services\PatientPortalService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/** My settings (/account/settings): personal, whitelisted, company-scoped, and separate for every user. */
class AccountSettingsTest extends AccessTestCase
{
    private function page(User $user)
    {
        return $this->signIn($user)->get('/account/settings');
    }

    public function test_every_staff_user_opens_their_own_page_and_the_company_hub_has_no_personal_group(): void
    {
        $lab = $this->createLab();

        foreach (['Owner', 'Receptionist', 'Technician', 'Accountant'] as $role) {
            $user = $role === 'Owner' ? $lab['owner'] : $this->staff($lab, $role);
            $this->page($user)->assertOk()->assertInertia(fn (Assert $p) => $p->component('Account/Settings')->has('preferences')->has('notifications.events')->has('branches')->where('sessions.supported', fn ($v) => is_bool($v)));
        }

        $hub = collect($this->signIn($lab['owner'])->get('/settings')->viewData('page')['props']['groups'])->pluck('key')->all();
        $this->assertNotContains('account', $hub);
    }

    public function test_preferences_are_stored_per_user_and_validated_against_a_whitelist(): void
    {
        $lab = $this->createLab();
        $a = $lab['owner'];
        $b = $this->staff($lab, 'Receptionist');

        $this->signIn($a)->putJson('/account/preferences', ['locale' => 'ur', 'theme' => 'dark', 'sidebar' => ['lab' => true], 'saved_views' => [['id' => 'view-0001', 'name' => 'Pending today', 'path' => '/orders', 'query' => 'status=pending']]])
            ->assertOk()->assertJsonPath('data.locale', 'ur')->assertJsonPath('data.theme', 'dark');

        $this->signIn($b)->getJson('/account/preferences')->assertOk()->assertJsonPath('data.locale', null);
        $this->signIn($a)->getJson('/account/preferences')->assertOk()->assertJsonPath('data.saved_views.0.name', 'Pending today');

        // one row per user, tied to the company
        $this->assertSame(1, DB::table('user_preferences')->where('user_id', $a->id)->count());
        $this->assertSame($a->company_id, DB::table('user_preferences')->where('user_id', $a->id)->value('company_id'));

        // anything outside the whitelist or with a wrong value is refused or dropped
        $this->signIn($a)->putJson('/account/preferences', ['locale' => 'fr'])->assertStatus(422);
        $this->signIn($a)->putJson('/account/preferences', ['theme' => 'purple'])->assertStatus(422);
        $this->signIn($a)->putJson('/account/preferences', ['password' => 'x', 'is_admin' => true, 'locale' => 'en'])->assertOk()->assertJsonMissingPath('data.password')->assertJsonMissingPath('data.is_admin');
        $this->assertStringNotContainsString('is_admin', (string) DB::table('user_preferences')->where('user_id', $a->id)->value('data'));
    }

    public function test_default_branch_must_be_one_the_user_may_use_and_other_devices_can_be_signed_out_with_the_password(): void
    {
        $lab = $this->createLab();
        $user = $this->staff($lab, 'Receptionist');

        $this->signIn($user)->putJson('/account/default-branch', ['branch_id' => $lab['branch']->id])->assertOk();
        $this->signIn($user)->putJson('/account/default-branch', ['branch_id' => '018f0000-0000-7000-8000-000000000000'])->assertStatus(422);

        $this->signIn($user)->postJson('/account/sessions/sign-out-others', ['password' => 'definitely-wrong'])->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_notification_choices_list_only_events_the_user_may_receive(): void
    {
        $lab = $this->createLab();
        $events = fn ($user) => collect($this->page($user)->viewData('page')['props']['notifications']['events'])->keys()->all();

        $this->assertContains('stock_alert', $events($lab['owner']));
        $this->assertNotContains('stock_alert', $events($this->staff($lab, 'Receptionist')));
    }

    public function test_the_patient_portal_login_has_no_my_settings(): void
    {
        $lab = $this->createLab();
        $patient = $this->asSystem(fn () => Patient::factory()->forBranch($lab['branch'])->create());
        $user = $this->inLab($lab, function () use ($lab, $patient) {
            $acc = app(PatientPortalService::class)->ensureAccount($patient, $lab['owner']);
            app(PatientPortalService::class)->completePasswordChange($acc->fresh(), 'a-new-strong-pass-9');

            return $acc->user;
        });
        $this->signIn($this->asSystem(fn () => User::query()->findOrFail($user->id)))->get('/account/settings')->assertNotFound();
    }
}
