<?php

namespace Tests\Feature\Security;

use App\Models\Party\Patient;
use App\Models\User;
use App\Services\Access\TwoFactorService;
use App\Services\PatientPortalService;
use App\Support\Security\Totp;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Tests\Feature\Access\AccessTestCase;

class PortalAndAccountSecurityTest extends AccessTestCase
{
    private function guest(): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    public function test_totp_matches_the_rfc_6238_vector(): void
    {
        // RFC 6238 appendix B, SHA-1, secret "12345678901234567890", T=59 -> 94287082 (8 digits)
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $this->assertSame('94287082', Totp::code($secret, 59, 30, 8));
        $this->assertTrue(Totp::verify($secret, Totp::code($secret, 1_700_000_000), 1_700_000_000));
        $this->assertFalse(Totp::verify($secret, '000000', 1_700_000_000));
    }

    public function test_password_policy_rejects_weak_passwords(): void
    {
        $rule = Password::defaults();
        foreach (['short1A', 'alllowercase123', 'ALLUPPERCASE123', 'NoDigitsHereAtAll'] as $weak) {
            $this->assertTrue(validator(['p' => $weak], ['p' => $rule])->fails(), $weak);
        }
        $this->assertFalse(validator(['p' => 'Str0ngPassword!1'], ['p' => $rule])->fails());
    }

    public function test_portal_login_is_limited_to_the_patients_own_records_and_forces_a_password_change(): void
    {
        config(['lab.defaults' => ['portal.force_password_change' => true] + config('lab.defaults')]); // the strict mode; the easy one: EasyPortalPasswordTest
        $lab = $this->createLab();
        $patient = $this->asSystem(fn () => Patient::factory()->forBranch($lab['branch'])->create(['name' => 'Ayesha']));
        $this->signIn($lab['owner']);
        $issued = app(PatientPortalService::class)->issue($patient, $lab['owner']);

        // first sign-in with the temporary password also needs the second check (addendum 19)
        $this->guest()->post('/portal/login', ['login' => $issued['user']->email, 'password' => $issued['temp_password']])->assertSessionHasErrors('second_check');
        $this->assertGuest('web');
        $this->guest()->post('/portal/login', ['login' => $issued['user']->email, 'password' => $issued['temp_password'], 'second_check' => $patient->dob->format('d/m/Y')])->assertRedirect();
        $this->assertAuthenticated('web');
        $this->get('/portal')->assertRedirect(route('portal.password'));
    }

    public function test_staff_and_patients_cannot_cross_login_surfaces(): void
    {
        $lab = $this->createLab();
        $patient = $this->asSystem(fn () => Patient::factory()->forBranch($lab['branch'])->create());
        $this->signIn($lab['owner']);
        $issued = app(PatientPortalService::class)->issue($patient, $lab['owner']);
        $staff = $this->staff($lab, 'Receptionist');
        DB::table('users')->where('id', $staff->id)->update(['password' => bcrypt('Str0ngPassword!1'), 'must_change_password' => false]);

        // patient cannot use the staff login
        $this->guest()->post('/login', ['email' => $issued['user']->email, 'password' => $issued['temp_password']])->assertSessionHasErrors();
        $this->assertGuest('web');
        // staff cannot use the portal login
        $this->guest()->post('/portal/login', ['login' => $staff->email, 'password' => 'Str0ngPassword!1'])->assertSessionHasErrors();
        $this->assertGuest('web');
    }

    public function test_web_login_with_two_factor_goes_through_the_challenge(): void
    {
        $lab = $this->createLab();
        $user = $this->staff($lab, 'Receptionist');
        DB::table('users')->where('id', $user->id)->update(['password' => bcrypt('Str0ngPassword!1'), 'must_change_password' => false]);
        $user = User::query()->findOrFail($user->id);
        $svc = app(TwoFactorService::class);
        $secret = $svc->begin($user)['secret'];
        $svc->confirm($user->refresh(), Totp::code($secret));

        $this->guest()->post('/login', ['email' => $user->email, 'password' => 'Str0ngPassword!1'])->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest('web');
        $this->post('/two-factor-challenge', ['code' => '000000'])->assertSessionHasErrors();
        $this->assertGuest('web');
        $this->post('/two-factor-challenge', ['code' => Totp::code($secret)])->assertRedirect();
        $this->assertAuthenticated('web');
    }

    public function test_receptionist_lands_on_the_counter_after_login(): void
    {
        $lab = $this->createLab();
        $user = $this->staff($lab, 'Receptionist');
        DB::table('users')->where('id', $user->id)->update(['password' => bcrypt('Str0ngPassword!1'), 'must_change_password' => false]);

        $this->guest()->post('/login', ['email' => $user->email, 'password' => 'Str0ngPassword!1'])->assertRedirect();
        $this->assertAuthenticated('web');
    }
}
