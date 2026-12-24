<?php

namespace Tests\Feature\Api;

use App\Models\Party\Patient;
use App\Models\Platform\Setting;
use App\Models\User;
use App\Services\Access\EffectivePermissions;
use App\Services\Access\TwoFactorService;
use App\Services\PatientPortalService;
use App\Support\Security\Totp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Access\AccessTestCase;

class ApiV1AuthTest extends AccessTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'api.tenant', 'throttle:api', 'token.permission:orders.create'])
            ->get('api/v1/_probe/orders', fn () => response()->json(['data' => ['ok' => true]]));
    }

    /** Authenticated API call with a clean guard/permission state (the test app is reused across requests). */
    private function api(string $token): static
    {
        $this->app['auth']->forgetGuards();
        app(EffectivePermissions::class)->flush();

        return $this->withToken($token);
    }

    private function login(string $email, string $password, array $extra = [])
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        return $this->withToken('')->postJson('/api/v1/auth/login', ['login' => $email, 'password' => $password, 'device_name' => 'phone'] + $extra);
    }

    /** A staff user with a known (non-temporary) password. */
    private function staffWithPassword(array $lab, string $role, string $password = 'Str0ngPassword!1'): User
    {
        $user = $this->staff($lab, $role);
        DB::table('users')->where('id', $user->id)->update(['password' => bcrypt($password)]);

        return User::query()->findOrFail($user->id);
    }

    public function test_staff_login_issues_a_token_whose_abilities_are_the_effective_permissions(): void
    {
        $lab = $this->createLab();
        $user = $this->staffWithPassword($lab, 'Receptionist');

        $res = $this->login($user->email, 'Str0ngPassword!1')->assertOk()->json('data');
        $this->assertSame('Bearer', $res['token_type']);
        $this->assertFalse($res['must_change_password']);
        $this->assertStringStartsWith('labp_', explode('|', $res['token'])[1]);
        $this->assertContains('orders.create', $res['abilities']);
        $this->assertContains('staff', $res['abilities']);
        $this->assertNotContains('results.approve', $res['abilities']);
        $this->assertEqualsCanonicalizing([...app(EffectivePermissions::class)->names($user), 'staff'], $res['abilities']);
        $this->assertSame(120, $res['rate_limit_per_minute']);
        $this->assertNotNull($res['expires_at']);
        $this->assertSame(64, strlen(DB::table('personal_access_tokens')->value('token')), 'only a sha256 is stored');

        $me = $this->api($res['token'])->getJson('/api/v1/me')->assertOk()->json('data');
        $this->assertSame($user->id, $me['id']);
        $this->assertSame($lab['company']->id, $me['company_id']);
        $this->api($res['token'])->getJson('/api/v1/access')->assertOk()->assertJsonPath('data.nav.landing.key', 'new_order');
    }

    public function test_every_error_has_one_json_shape(): void
    {
        $this->withToken('')->getJson('/api/v1/me')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated')->assertJsonPath('error.status', 401)->assertJsonStructure(['error' => ['code', 'message', 'status', 'request_id']]);
        $this->getJson('/api/v1/nope')->assertNotFound()->assertJsonPath('error.code', 'not_found');
        $this->putJson('/api/v1/ping')->assertStatus(405)->assertJsonPath('error.code', 'method_not_allowed');
        $this->login('', '')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['errors' => ['login', 'password']]]);
        $this->login('nobody@x.test', 'whatever')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->getJson('/api/v1/ping')->assertOk()->assertJsonPath('data.status', 'ok')->assertHeader('X-Request-Id')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_route_permission_needs_both_the_token_ability_and_the_live_permission(): void
    {
        $lab = $this->createLab();
        $recep = $this->staffWithPassword($lab, 'Receptionist');
        $tech = $this->staffWithPassword($lab, 'Technician');

        $token = $this->login($recep->email, 'Str0ngPassword!1')->json('data.token');
        $this->api($token)->getJson('/api/v1/_probe/orders')->assertOk();

        $techToken = $this->login($tech->email, 'Str0ngPassword!1')->json('data.token');
        $this->api($techToken)->getJson('/api/v1/_probe/orders')->assertForbidden()->assertJsonPath('error.code', 'forbidden');

        // a narrower token (created from a broader one) is refused even though its owner may do it
        $narrow = $this->api($token)->postJson('/api/v1/auth/tokens', ['name' => 'kiosk', 'abilities' => ['patients.view']])->assertCreated()->json('data.token');
        $this->api($narrow)->getJson('/api/v1/_probe/orders')->assertForbidden();
        $this->api($narrow)->getJson('/api/v1/me')->assertOk();

        // revoking the permission (a per-user deny) takes effect on the existing token immediately
        $this->signIn($lab['owner'])->putJson("/access/users/{$recep->id}/overrides", ['grants' => [], 'denies' => [['permission' => 'orders.create']]])->assertOk();
        $this->api($token)->getJson('/api/v1/_probe/orders')->assertForbidden();
    }

    public function test_token_management_cannot_widen_and_cannot_touch_other_peoples_tokens(): void
    {
        $lab = $this->createLab();
        $a = $this->staffWithPassword($lab, 'Receptionist');
        $b = $this->staffWithPassword($lab, 'Receptionist');
        $ta = $this->login($a->email, 'Str0ngPassword!1')->json('data.token');
        $tb = $this->login($b->email, 'Str0ngPassword!1')->json('data.token');

        $made = $this->api($ta)->postJson('/api/v1/auth/tokens', ['name' => 'wide', 'abilities' => ['patients.view', 'results.approve', 'users.create']])->assertCreated()->json('data');
        $this->assertEqualsCanonicalizing(['patients.view', 'staff'], $made['token_info']['abilities']);

        $list = $this->api($ta)->getJson('/api/v1/auth/tokens')->assertOk()->json('data');
        $this->assertCount(2, $list);
        $this->assertStringNotContainsString($made['token'], json_encode($list), 'secrets are shown once');

        $bTokenId = DB::table('personal_access_tokens')->where('tokenable_id', $b->id)->value('id');
        $this->api($ta)->deleteJson("/api/v1/auth/tokens/{$bTokenId}")->assertNotFound();
        $this->api($tb)->getJson('/api/v1/me')->assertOk();

        $this->api($ta)->deleteJson("/api/v1/auth/tokens/{$made['token_info']['id']}")->assertOk();
        $this->api($made['token'])->getJson('/api/v1/me')->assertUnauthorized();

        $this->api($ta)->deleteJson('/api/v1/auth/logout')->assertOk();
        $this->api($ta)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_temporary_password_tokens_only_change_the_password(): void
    {
        $lab = $this->createLab();
        $temp = $this->signIn($lab['owner'])->postJson('/access/users', $this->userPayload($lab, 'Receptionist', ['email' => 'api-new@lab.test']))->json('data.temp_password');

        $res = $this->login('api-new@lab.test', $temp)->assertOk()->json('data');
        $this->assertTrue($res['must_change_password']);
        $this->assertSame(['password:change'], $res['abilities']);

        $this->api($res['token'])->getJson('/api/v1/me')->assertForbidden();
        $this->api($res['token'])->getJson('/api/v1/_probe/orders')->assertForbidden();
        $this->api($res['token'])->postJson('/api/v1/auth/tokens', ['name' => 'x'])->assertForbidden();

        $this->api($res['token'])->postJson('/api/v1/auth/password', ['current_password' => 'wrong', 'password' => 'NewStrongPass9', 'password_confirmation' => 'NewStrongPass9'])->assertStatus(422);
        $this->api($res['token'])->postJson('/api/v1/auth/password', ['current_password' => $temp, 'password' => 'weak', 'password_confirmation' => 'weak'])->assertStatus(422)->assertJsonValidationErrors('password', 'error.errors');
        $new = $this->api($res['token'])->postJson('/api/v1/auth/password', ['current_password' => $temp, 'password' => 'NewStrongPass9', 'password_confirmation' => 'NewStrongPass9'])->assertOk()->json('data');

        $this->assertFalse($new['must_change_password']);
        $this->assertContains('orders.view', $new['abilities']);
        $this->api($res['token'])->getJson('/api/v1/me')->assertUnauthorized();   // the old token died with the password change
        $this->api($new['token'])->getJson('/api/v1/_probe/orders')->assertOk();
    }

    public function test_an_expired_temporary_password_is_refused(): void
    {
        $lab = $this->createLab();
        $temp = $this->signIn($lab['owner'])->postJson('/access/users', $this->userPayload($lab, 'Receptionist', ['email' => 'late@lab.test']))->json('data.temp_password');
        $this->travel(100)->hours();

        $this->login('late@lab.test', $temp)->assertStatus(422);
    }

    public function test_inactive_users_platform_admins_and_foreign_branches_are_refused(): void
    {
        $lab = $this->createLab();
        $user = $this->staffWithPassword($lab, 'Receptionist');
        $token = $this->login($user->email, 'Str0ngPassword!1')->json('data.token');

        $other = $this->createLab('Other');
        $this->api($token)->withHeader('X-Branch-Id', $other['branch']->id)->getJson('/api/v1/me')->assertForbidden();
        $this->api($token)->withHeader('X-Branch-Id', $lab['branch']->id)->getJson('/api/v1/me')->assertOk();

        DB::table('users')->where('id', $user->id)->update(['is_active' => false]);
        $this->api($token)->getJson('/api/v1/me')->assertUnauthorized();
        $this->login($user->email, 'Str0ngPassword!1')->assertStatus(422);

        $platform = User::factory()->create(['password' => bcrypt('Str0ngPassword!1')]);
        $this->login($platform->email, 'Str0ngPassword!1')->assertForbidden();
    }

    public function test_patient_portal_accounts_get_patient_only_tokens(): void
    {
        $lab = $this->createLab();
        $patient = $this->asSystem(fn () => Patient::factory()->forBranch($lab['branch'])->create(['name' => 'Ayesha']));
        $this->signIn($lab['owner']);
        Setting::put('portal', 'portal.force_password_change', true); // off by default: the printed password simply keeps working
        $issued = app(PatientPortalService::class)->issue($patient, $lab['owner']);

        $first = $this->login($issued['user']->email, $issued['temp_password'])->assertOk()->json('data');
        $this->assertTrue($first['must_change_password']);
        $this->assertSame(['password:change'], $first['abilities']);

        $changed = $this->api($first['token'])->postJson('/api/v1/auth/password', ['current_password' => $issued['temp_password'], 'password' => 'PatientPass123', 'password_confirmation' => 'PatientPass123'])->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['portal.view_own', 'patient'], $changed['abilities']);
        $this->assertFalse(DB::table('patient_portal_accounts')->where('patient_id', $patient->id)->value('must_change_password'));

        $this->api($changed['token'])->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.account_type', 'patient');
        $this->api($changed['token'])->getJson('/api/v1/_probe/orders')->assertForbidden();
        $this->api($changed['token'])->getJson('/api/v1/access')->assertOk()->assertJsonPath('data.nav.landing.key', 'portal');
    }

    public function test_per_token_rate_limits_and_login_throttling(): void
    {
        $lab = $this->createLab();
        $user = $this->staffWithPassword($lab, 'Receptionist');
        $token = $this->login($user->email, 'Str0ngPassword!1')->json('data.token');
        $limited = $this->api($token)->postJson('/api/v1/auth/tokens', ['name' => 'slow', 'rate_limit_per_minute' => 3])->assertCreated()->json('data.token');

        foreach (range(1, 3) as $i) {
            $this->api($limited)->getJson('/api/v1/me')->assertOk();
        }
        $this->api($limited)->getJson('/api/v1/me')->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests')->assertHeader('Retry-After');
        $this->api($token)->getJson('/api/v1/me')->assertOk();   // other tokens have their own bucket

        $this->api($token)->postJson('/api/v1/auth/tokens', ['name' => 'huge', 'rate_limit_per_minute' => 99999])->assertStatus(422);

        $last = null;
        foreach (range(1, 12) as $i) {
            $last = $this->login($user->email, 'wrong-password');
        }
        $last->assertStatus(429);
        $this->login($user->email, 'Str0ngPassword!1')->assertStatus(429);   // locked out even with the right password until the window passes
    }

    public function test_two_factor_is_required_for_token_login_when_enabled(): void
    {
        $lab = $this->createLab();
        $user = $this->staffWithPassword($lab, 'Receptionist');
        $svc = app(TwoFactorService::class);
        $secret = $svc->begin($user)['secret'];
        $codes = $svc->confirm($user->refresh(), Totp::code($secret));
        $this->assertCount(8, $codes);

        $this->login($user->email, 'Str0ngPassword!1')->assertStatus(422)->assertJsonValidationErrors('otp', 'error.errors');
        $this->login($user->email, 'Str0ngPassword!1', ['otp' => '000000'])->assertStatus(422);
        $this->login($user->email, 'Str0ngPassword!1', ['otp' => Totp::code($secret)])->assertOk();
        // a recovery code works once
        $this->login($user->email, 'Str0ngPassword!1', ['otp' => $codes[0]])->assertOk();
        $this->login($user->email, 'Str0ngPassword!1', ['otp' => $codes[0]])->assertStatus(422);
    }
}
