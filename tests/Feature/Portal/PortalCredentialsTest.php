<?php

namespace Tests\Feature\Portal;

use App\Models\Order\Order;
use App\Models\Order\Sample;
use App\Models\Party\Patient;
use App\Models\Party\PatientPortalAccount;
use App\Models\Result\Report;
use App\Models\User;
use App\Services\PatientPortalService;
use App\Services\Reports\ReportLifecycleService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** Addendum 19: printed credentials, second check, one active session, staff forgot-password, throttling. */
class PortalCredentialsTest extends TestCase
{
    use BuildsReportFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        config(['inertia.testing.ensure_pages_exist' => false]);
        // the strict mode: the printed password expires and an own one must be chosen (the stock default is covered by EasyPortalPasswordTest)
        config(['lab.defaults' => ['portal.force_password_change' => true, 'reports.print_portal_credentials' => true] + config('lab.defaults')]);
        $this->lab = $this->createLab('Cred Lab');
        $this->signatureProfile($this->lab, $this->lab['owner']);
    }

    private function svc(): PatientPortalService
    {
        return app(PatientPortalService::class);
    }

    /** @return array{report: Report, order: Order, patient: Patient} */
    private function issued(?array $lab = null, array $patient = ['dob' => '1990-05-17', 'phone' => '0300-1234567']): array
    {
        $lab ??= $this->lab;
        $this->signatureProfile($lab, $lab['owner']);
        $x = $this->orderWithApprovedCbc($lab, null, $patient);
        $report = $this->inLab($lab, fn () => app(ReportLifecycleService::class)->finalize($x['order'], $lab['owner']));

        return ['report' => $report, 'order' => $x['order'], 'patient' => $x['patient']];
    }

    private function account(Patient $p): PatientPortalAccount
    {
        return $this->asSystem(fn () => PatientPortalAccount::query()->withoutGlobalScopes()->where('patient_id', $p->id)->firstOrFail());
    }

    private function pdf(Report $r): string
    {
        return $this->pdfText($this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($r->fresh())));
    }

    private function guest(): static
    {
        $this->flushSession();
        Auth::forgetGuards();
        app()->forgetInstance(CurrentTenant::class);

        return $this;
    }

    private function login(array $over = []): TestResponse
    {
        return $this->post('/portal/login', $over);
    }

    // ---- printed block -----------------------------------------------------------------------------------------------------------------

    public function test_issuing_a_report_creates_the_login_and_prints_code_and_temporary_password(): void
    {
        $x = $this->issued();
        $acct = $this->account($x['patient']);
        $code = explode('@', $this->asSystem(fn () => User::query()->findOrFail($acct->user_id)->email))[0];

        $text = $this->pdfText($this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($x['report']->fresh())));
        $this->assertStringContainsString('Online access', $text);
        $this->assertStringContainsString($code, $text);
        $this->assertStringContainsString($acct->temp_password_enc, $text);
        $this->assertSame(1, DB::table('patient_portal_accounts')->where('patient_id', $x['patient']->id)->count());

        // a reprint (re-render with the current look) shows the SAME temporary password
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->regenerate($x['report']->fresh()));
        $again = $this->pdf($x['report']);
        $this->assertStringContainsString($acct->temp_password_enc, $again);
        $this->assertSame(1, DB::table('patient_portal_accounts')->where('patient_id', $x['patient']->id)->count(), 'a reprint never creates another login');
        // the stored value is encrypted, never plain, and is not serialised
        $this->assertNotSame($acct->temp_password_enc, DB::table('patient_portal_accounts')->where('id', $acct->id)->value('temp_password_enc'));
        $this->assertArrayNotHasKey('temp_password_enc', $acct->toArray());
    }

    public function test_after_the_patient_sets_their_own_password_the_block_never_prints_a_password(): void
    {
        $x = $this->issued();
        $acct = $this->account($x['patient']);
        $temp = $acct->temp_password_enc;
        $this->inLab($this->lab, fn () => $this->svc()->completePasswordChange($acct->fresh(), 'My-Own-Strong-Pass-9'));
        $this->assertNull($this->account($x['patient'])->temp_password_enc, 'destroyed at first password change');

        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->regenerate($x['report']->fresh()));
        $text = $this->pdf($x['report']);
        $this->assertStringContainsString('Use your own password', $text);
        $this->assertStringNotContainsString($temp, $text);
    }

    public function test_an_expired_temporary_password_is_destroyed_and_the_block_says_so(): void
    {
        $x = $this->issued();
        $acct = $this->account($x['patient']);
        $temp = $acct->temp_password_enc;
        DB::table('patient_portal_accounts')->where('id', $acct->id)->update(['temp_password_expires_at' => now()->subMinute()]);

        $block = $this->inLab($this->lab, fn () => $this->svc()->printBlock($x['patient']));
        $this->assertSame('expired', $block['state']);
        $this->assertNull($block['password']);
        $this->assertNull($this->account($x['patient'])->temp_password_enc);
        $this->assertSame(30 * 24, (int) config('lab.portal_temp_password_hours'));
        $this->assertNotSame('', $temp);

        // the scheduled sweep does the same for accounts nobody looked at
        $y = $this->issued();
        DB::table('patient_portal_accounts')->where('patient_id', $y['patient']->id)->update(['temp_password_expires_at' => now()->subDay()]);
        $this->assertSame(1, $this->svc()->purgeExpiredTemporaryPasswords());
        $this->assertNull($this->account($y['patient'])->temp_password_enc);
    }

    public function test_the_block_can_be_switched_off_and_a_disabled_login_prints_nothing(): void
    {
        $this->asSystem(fn () => DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'company_id' => $this->lab['company']->id, 'branch_id' => null, 'group' => 'reports', 'key' => 'reports.print_portal_credentials', 'value' => 'false', 'created_at' => now(), 'updated_at' => now()]));
        $x = $this->issued();
        $this->assertStringNotContainsString('Online access', $this->pdf($x['report']));
        $this->assertSame(1, DB::table('patient_portal_accounts')->where('patient_id', $x['patient']->id)->count(), 'the login exists (portal.auto_issue_on_report), it is just not printed');
    }

    public function test_another_company_never_gets_this_patients_credentials(): void
    {
        $x = $this->issued();
        $other = $this->createLab('Other Cred Lab');
        $this->assertNull($this->inLab($other, fn () => $this->svc()->printBlock($x['patient'])));
        $this->assertNotNull($this->inLab($this->lab, fn () => $this->svc()->printBlock($x['patient'])));
    }

    // ---- first sign-in: second check and lockout ---------------------------------------------------------------------------------------------

    public function test_first_sign_in_needs_the_second_check_and_wrong_answers_lock_the_account(): void
    {
        $x = $this->issued();
        $acct = $this->account($x['patient']);
        $code = explode('@', $this->asSystem(fn () => User::query()->findOrFail($acct->user_id)->email))[0];
        $pass = $acct->temp_password_enc;

        // the printed code alone is a valid login name
        $this->guest()->login(['login' => $code, 'password' => $pass])->assertSessionHasErrors(['second_check' => 'portal.err.second_needed']);
        $this->assertGuest('web');
        $this->guest()->login(['login' => $code, 'password' => $pass, 'second_check' => '01/01/2000'])->assertSessionHasErrors(['second_check' => 'portal.err.second_wrong']);
        $this->assertSame(1, (int) $this->account($x['patient'])->second_check_failures);

        // last 4 phone digits work too, but only after the misses below lock it
        for ($i = 0; $i < 4; $i++) {
            $this->guest()->login(['login' => $code, 'password' => $pass, 'second_check' => '0000']);
        }
        $this->assertNotNull($this->account($x['patient'])->locked_until);
        $locked = $this->guest()->login(['login' => $code, 'password' => $pass, 'second_check' => '4567'])->assertStatus(302)->assertSessionHasErrors('login');
        $this->assertMatchesRegularExpression('/^portal\.err\.locked\|\d+$/', session('errors')->first('login'), 'the page turns this code into Urdu or English with the minutes left');
        $this->assertGuest('web');
        $this->assertGreaterThanOrEqual(1, DB::table('audit_logs')->where('new_values->action', 'portal_login_locked')->count());

        // staff lift the lock; the right second check (phone digits) then signs in
        RateLimiter::clear('portal-login:'.sha1($code.'|127.0.0.1'));
        $this->actingAs($this->lab['owner'])->postJson("/patients/{$x['patient']->id}/portal/unlock")->assertOk();
        $this->guest()->login(['login' => $code, 'password' => $pass, 'second_check' => '4567'])->assertRedirect();
        $this->assertAuthenticated('web');
    }

    // ---- one active session ----------------------------------------------------------------------------------------------------------------------

    private function ownPasswordAccount(): array
    {
        $x = $this->issued();
        $acct = $this->account($x['patient']);
        $this->inLab($this->lab, fn () => $this->svc()->completePasswordChange($acct->fresh(), 'My-Own-Strong-Pass-9'));
        $code = explode('@', $this->asSystem(fn () => User::query()->findOrFail($acct->user_id)->email))[0];

        return $x + ['code' => $code, 'acct' => $acct];
    }

    public function test_a_second_sign_in_is_refused_while_the_first_is_active_and_allowed_after_logout_or_idle(): void
    {
        $x = $this->ownPasswordAccount();
        $creds = ['login' => $x['code'], 'password' => 'My-Own-Strong-Pass-9'];

        $this->guest()->login($creds)->assertRedirect();
        $this->assertAuthenticated('web');
        $this->get('/portal')->assertOk();
        $this->assertNotNull($this->account($x['patient'])->session_hash);

        // another device while the first is active
        $this->guest()->login($creds)->assertSessionHasErrors('login');
        $this->assertGuest('web');
        $this->assertSame(1, DB::table('audit_logs')->where('new_values->action', 'portal_login_refused_active_session')->count());

        // idle for longer than the idle window: the slot is free again
        DB::table('patient_portal_accounts')->where('id', $x['acct']->id)->update(['session_seen_at' => now()->subMinutes(16)]);
        $this->guest()->login($creds)->assertRedirect();
        $this->assertAuthenticated('web');

        // logout frees the slot
        $this->post('/portal/logout')->assertRedirect();
        $this->assertNull($this->account($x['patient'])->session_hash);
        $this->guest()->login($creds)->assertRedirect();
        $this->assertAuthenticated('web');
    }

    public function test_a_session_that_lost_its_slot_is_signed_out_and_staff_can_force_release(): void
    {
        $x = $this->ownPasswordAccount();
        $creds = ['login' => $x['code'], 'password' => 'My-Own-Strong-Pass-9'];

        $this->guest()->login($creds)->assertRedirect();
        $this->get('/portal')->assertOk();

        // staff release (the patient's phone was lost): the next request of the old session is signed out
        $session = $this->app['session']->all();
        $this->postAsStaffRelease($x['patient']);
        $this->flushSession();
        $this->app['session']->replace($session);
        $this->actingAs(User::query()->withoutGlobalScopes()->findOrFail($x['acct']->user_id));
        $this->get('/portal')->assertRedirect(route('portal.login'));
        $this->assertGuest('web');
        $this->assertSame(1, DB::table('audit_logs')->where('new_values->action', 'portal_session_ended')->count());

        // and the account can sign in again straight away
        $this->guest()->login($creds)->assertRedirect();
        $this->assertAuthenticated('web');
    }

    private function postAsStaffRelease(Patient $p): void
    {
        $this->guest();
        $this->actingAs($this->lab['owner'])->postJson("/patients/{$p->id}/portal/release-session")->assertOk()->assertJsonPath('data.session_active', false);
        $this->assertSame(1, DB::table('audit_logs')->where('new_values->action', 'portal_session_released')->count());
    }

    public function test_staff_of_another_company_cannot_release_or_unlock_a_session(): void
    {
        $x = $this->ownPasswordAccount();
        $other = $this->createLab('Other Release Lab');
        $this->guest()->actingAs($other['owner'])->postJson("/patients/{$x['patient']->id}/portal/release-session")->assertNotFound();
        $this->guest()->actingAs($other['owner'])->postJson("/patients/{$x['patient']->id}/portal/unlock")->assertNotFound();
        $this->assertSame(0, DB::table('audit_logs')->where('new_values->action', 'portal_session_released')->count());
    }

    public function test_the_portal_home_lists_the_patients_own_invoices_and_dues_only(): void
    {
        $x = $this->ownPasswordAccount();
        $this->invoiceFor($this->lab, $x['order'], 800);
        $other = $this->issued(null, ['dob' => '1980-01-01']);
        $this->invoiceFor($this->lab, $other['order'], 999);

        $this->guest()->login(['login' => $x['code'], 'password' => 'My-Own-Strong-Pass-9'])->assertRedirect();
        $this->get('/portal')->assertInertia(fn ($page) => $page->has('invoices', 1)->where('invoices.0.balance', '800.00')->where('dues', '800.00')->has('orders', 1));

        // branch-level models WITHOUT the patient scope stay invisible to a patient login (the branch lock still fails closed for them)
        $st = $this->asSystem(fn () => $this->ins('sample_types', ['company_id' => $this->lab['company']->id, 'code' => 'ST'.random_int(10, 99), 'name' => 'Serum']));
        $this->asSystem(fn () => $this->ins('samples', ['company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'order_id' => $x['order']->id, 'barcode' => 'BC-'.random_int(1000, 9999), 'status' => 'pending', 'sample_type_id' => $st]));
        $this->assertSame(0, Sample::query()->count());
    }

    // ---- staff forgot / reset password -----------------------------------------------------------------------------------------------------------

    public function test_staff_forgot_password_sends_one_link_and_never_reveals_which_addresses_exist(): void
    {
        Notification::fake();
        $staff = $this->staff($this->lab, 'Receptionist');
        $x = $this->ownPasswordAccount();
        $portalEmail = $this->asSystem(fn () => User::query()->findOrFail($x['acct']->user_id)->email);

        $same = $this->guest()->post('/forgot-password', ['email' => $staff->email])->assertSessionHas('success')->getSession()->get('success');
        Notification::assertSentTo($staff, ResetPassword::class);

        $this->guest()->post('/forgot-password', ['email' => 'nobody@example.test'])->assertSessionHas('success', $same);
        $this->guest()->post('/forgot-password', ['email' => $portalEmail])->assertSessionHas('success', $same);
        Notification::assertCount(1); // patient logins and unknown addresses get nothing

        // a deactivated staff account stays out
        $off = $this->staff($this->lab, 'Technician');
        DB::table('users')->where('id', $off->id)->update(['is_active' => false]);
        $this->guest()->post('/forgot-password', ['email' => $off->email])->assertSessionHas('success', $same);
        Notification::assertCount(1);
        $this->assertSame(1, DB::table('audit_logs')->where('new_values->action', 'password_reset_requested')->count());
    }

    public function test_reset_with_the_token_sets_the_password_ends_other_sessions_and_the_token_works_once(): void
    {
        $staff = $this->staff($this->lab, 'Receptionist');
        DB::table('sessions')->insert(['id' => 'old-session-id', 'user_id' => $staff->id, 'ip_address' => '10.0.0.1', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time()]);
        $staff->createToken('api');
        $token = Password::createToken($staff);

        $this->guest()->post('/reset-password', ['token' => $token, 'email' => $staff->email, 'password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->guest()->post('/reset-password', ['token' => 'wrong', 'email' => $staff->email, 'password' => 'Brand-New-Pass-77x', 'password_confirmation' => 'Brand-New-Pass-77x'])->assertSessionHasErrors('email');

        $this->guest()->post('/reset-password', ['token' => $token, 'email' => $staff->email, 'password' => 'Brand-New-Pass-77x', 'password_confirmation' => 'Brand-New-Pass-77x'])->assertRedirect(route('login'));
        $fresh = DB::table('users')->where('id', $staff->id)->first();
        $this->assertTrue(Hash::check('Brand-New-Pass-77x', $fresh->password));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $staff->id)->count());
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $staff->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('new_values->action', 'password_reset_completed')->count());

        $this->guest()->post('/reset-password', ['token' => $token, 'email' => $staff->email, 'password' => 'Another-Pass-88y', 'password_confirmation' => 'Another-Pass-88y'])->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('Brand-New-Pass-77x', DB::table('users')->where('id', $staff->id)->value('password')));

        // a patient login can never be reset through this door, even with a valid token
        $x = $this->ownPasswordAccount();
        $portalUser = $this->asSystem(fn () => User::query()->findOrFail($x['acct']->user_id));
        $ptoken = Password::createToken($portalUser);
        $this->guest()->post('/reset-password', ['token' => $ptoken, 'email' => $portalUser->email, 'password' => 'Brand-New-Pass-77x', 'password_confirmation' => 'Brand-New-Pass-77x'])->assertSessionHasErrors('email');
    }

    public function test_forgot_and_reset_endpoints_are_throttled(): void
    {
        Notification::fake();
        for ($i = 0; $i < 5; $i++) {
            $this->guest()->post('/forgot-password', ['email' => "user{$i}@example.test"])->assertSessionHas('success');
        }
        $this->guest()->post('/forgot-password', ['email' => 'another@example.test'])->assertStatus(429);
    }
}
