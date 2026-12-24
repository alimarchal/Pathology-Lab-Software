<?php

namespace Tests\Feature\Portal;

use App\Models\Order\Order;
use App\Models\Party\Patient;
use App\Models\Party\PatientPortalAccount;
use App\Models\Result\Report;
use App\Models\User;
use App\Services\PatientPortalService;
use App\Services\Reports\ReportLifecycleService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/**
 * The patient portal as an attacker or an unlucky patient meets it: other patients' ids, held reports, a session that went idle, a disabled login,
 * a temporary password that ran out, a lock that wears off. Two patients of one lab (Ayesha, Bilal) and a third in a rival lab.
 */
class PortalAccessControlTest extends TestCase
{
    use BuildsReportFixtures, RefreshDatabase;

    private array $lab;

    private array $ayesha;

    private array $bilal;

    private const OWN = 'My-Own-Strong-Pass-9';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        config(['inertia.testing.ensure_pages_exist' => false]);
        // the strict mode: the printed password expires and an own one must be chosen (the stock default is covered by EasyPortalPasswordTest)
        config(['lab.defaults' => ['portal.force_password_change' => true, 'reports.print_portal_credentials' => true] + config('lab.defaults')]);
        $this->lab = $this->createLab('Portal Access Lab');
        $this->ayesha = $this->patientWithReport($this->lab, 'Ayesha Khan', '0300-1111111');
        $this->bilal = $this->patientWithReport($this->lab, 'Bilal Ahmed', '0300-2222222');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{patient: Patient, report: Report, order: Order, code: string, account: PatientPortalAccount} */
    private function patientWithReport(array $lab, string $name, string $phone): array
    {
        $this->signatureProfile($lab, $lab['owner']);
        $x = $this->orderWithApprovedCbc($lab, null, ['name' => $name, 'phone' => $phone, 'dob' => '1990-05-17']);
        $report = $this->inLab($lab, fn () => app(ReportLifecycleService::class)->finalize($x['order'], $lab['owner']));
        $account = $this->asSystem(fn () => PatientPortalAccount::query()->withoutGlobalScopes()->where('patient_id', $x['patient']->id)->firstOrFail());
        $code = explode('@', $this->asSystem(fn () => User::query()->findOrFail($account->user_id)->email))[0];

        return ['patient' => $x['patient'], 'report' => $report->fresh(), 'order' => $x['order'], 'code' => $code, 'account' => $account];
    }

    private function guest(): static
    {
        $this->flushSession();
        Auth::forgetGuards();
        app()->forgetInstance(CurrentTenant::class);
        RateLimiter::clear('x');

        return $this;
    }

    /** Sign in with a password of the patient's own (skips the first-visit steps, which PortalCredentialsTest covers). */
    private function signIn(array $p): TestResponse
    {
        $this->inLab($this->lab, fn () => app(PatientPortalService::class)->completePasswordChange($p['account']->fresh(), self::OWN));

        return $this->guest()->post('/portal/login', ['login' => $p['code'], 'password' => self::OWN]);
    }

    private function row(array $p): object
    {
        return $this->asSystem(fn () => DB::table('patient_portal_accounts')->where('id', $p['account']->id)->first());
    }

    private function audit(string $action): int
    {
        return DB::table('audit_logs')->where('new_values->action', $action)->count();
    }

    public function test_a_patient_can_open_their_own_report_and_never_a_neighbours_by_guessing_the_id(): void
    {
        $this->signIn($this->ayesha)->assertRedirect();
        $this->assertAuthenticated('web');

        $this->get("/portal/reports/{$this->ayesha['report']->id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->getJson('/portal/reports')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->ayesha['report']->id);

        $this->get("/portal/reports/{$this->bilal['report']->id}")->assertNotFound();
        $this->get("/portal/reports/{$this->bilal['report']->id}/pdf")->assertNotFound();
        $this->get('/portal/reports/00000000-0000-7000-8000-000000000000/pdf')->assertNotFound();
        $this->get('/portal/reports/not-a-uuid/pdf')->assertNotFound();
        $this->assertStringNotContainsString('Bilal', $this->get('/portal')->assertOk()->getContent());
    }

    public function test_the_portal_home_and_trends_carry_nothing_of_another_patient(): void
    {
        $this->signIn($this->ayesha);
        $home = $this->get('/portal')->assertOk()->viewData('page')['props'];

        $this->assertSame([$this->ayesha['report']->id], array_column($home['reports'], 'id'));
        $this->assertSame([$this->ayesha['order']->id], array_column($home['orders'], 'id'));
        $json = json_encode($home);
        foreach (['Bilal', $this->bilal['order']->order_no, $this->bilal['patient']->mrn, $this->bilal['report']->report_no] as $secret) {
            $this->assertStringNotContainsString((string) $secret, $json);
        }

        $paramOfBilal = $this->asSystem(fn () => DB::table('results')->join('order_items', 'order_items.id', '=', 'results.order_item_id')->where('order_items.order_id', $this->bilal['order']->id)->value('results.parameter_id'));
        $this->get('/portal/trends/'.$paramOfBilal)->assertStatus(200);
        $this->assertStringNotContainsString($this->bilal['patient']->name, $this->get('/portal/trends/'.$paramOfBilal)->getContent());
    }

    public function test_a_report_the_lab_is_still_holding_is_invisible_and_cannot_be_downloaded(): void
    {
        $this->signIn($this->ayesha);
        $this->asSystem(fn () => DB::table('reports')->where('id', $this->ayesha['report']->id)->update(['released_at' => null]));

        $this->getJson('/portal/reports')->assertOk()->assertJsonCount(0, 'data');
        $this->get("/portal/reports/{$this->ayesha['report']->id}/pdf")->assertNotFound();
        $this->get("/portal/reports/{$this->ayesha['report']->id}")->assertNotFound();

        $this->asSystem(fn () => DB::table('reports')->where('id', $this->ayesha['report']->id)->update(['released_at' => now()]));
        $this->get("/portal/reports/{$this->ayesha['report']->id}/pdf")->assertOk();
    }

    public function test_a_session_idle_past_the_window_is_signed_out_and_frees_the_slot_but_a_slightly_idle_one_carries_on(): void
    {
        $this->signIn($this->ayesha);
        $this->get('/portal')->assertOk();

        DB::table('patient_portal_accounts')->where('id', $this->ayesha['account']->id)->update(['session_seen_at' => now()->subMinutes(14)]);
        $this->get('/portal')->assertOk();
        $this->assertGreaterThan(now()->subMinute()->timestamp, Carbon::parse($this->row($this->ayesha)->session_seen_at)->timestamp, 'activity renewed the idle clock');

        DB::table('patient_portal_accounts')->where('id', $this->ayesha['account']->id)->update(['session_seen_at' => now()->subMinutes(16)]);
        $this->get('/portal')->assertRedirect(route('portal.login'));
        $this->assertGuest('web');
        $this->assertNull($this->row($this->ayesha)->session_hash, 'the idle session gave the slot back');
        $this->assertSame(1, $this->audit('portal_session_idle_expired'));
        $this->get("/portal/reports/{$this->ayesha['report']->id}/pdf")->assertRedirect();
    }

    public function test_an_idle_session_answers_a_json_call_with_a_401_not_with_data(): void
    {
        $this->signIn($this->ayesha);
        DB::table('patient_portal_accounts')->where('id', $this->ayesha['account']->id)->update(['session_seen_at' => now()->subMinutes(30)]);

        $this->getJson('/portal/reports')->assertUnauthorized()->assertJsonPath('error.code', 'portal_session_ended');
    }

    public function test_a_temporary_password_that_ran_out_is_wiped_refused_and_a_counter_reset_makes_a_fresh_one_work(): void
    {
        $temp = $this->row($this->ayesha)->temp_password_enc;
        $this->assertNotNull($temp);
        $plain = $this->asSystem(fn () => PatientPortalAccount::query()->withoutGlobalScopes()->findOrFail($this->ayesha['account']->id)->temp_password_enc);
        DB::table('patient_portal_accounts')->where('id', $this->ayesha['account']->id)->update(['temp_password_expires_at' => now()->subMinute()]);

        $this->guest()->post('/portal/login', ['login' => $this->ayesha['code'], 'password' => $plain, 'second_check' => '1111'])->assertSessionHasErrors(['login' => 'portal.err.expired']);
        $this->assertGuest('web');
        $this->assertNull($this->row($this->ayesha)->temp_password_enc, 'the expired password is no longer stored');

        // the counter issues a new one: it works with the second check, and the expired one still does not
        $new = $this->actingAs($this->lab['owner'])->postJson("/patients/{$this->ayesha['patient']->id}/portal/reset")->assertOk()->json('temp_password');
        $this->assertNotSame($plain, $new);
        $this->guest()->post('/portal/login', ['login' => $this->ayesha['code'], 'password' => $plain, 'second_check' => '1111'])->assertSessionHasErrors('login');
        $this->guest()->post('/portal/login', ['login' => $this->ayesha['code'], 'password' => $new, 'second_check' => '1111'])->assertRedirect();
        $this->assertAuthenticated('web');
    }

    public function test_a_lock_wears_off_after_the_lock_time_and_a_good_sign_in_clears_the_counter(): void
    {
        $plain = $this->asSystem(fn () => PatientPortalAccount::query()->withoutGlobalScopes()->findOrFail($this->ayesha['account']->id)->temp_password_enc);
        $max = (int) config('lab.portal_second_check_max', 5);

        for ($i = 0; $i < $max; $i++) {
            RateLimiter::clear('portal-login:'.sha1($this->ayesha['code'].'|127.0.0.1'));
            $this->guest()->post('/portal/login', ['login' => $this->ayesha['code'], 'password' => $plain, 'second_check' => '0000']);
        }
        $this->assertNotNull($this->row($this->ayesha)->locked_until);

        $this->guest()->post('/portal/login', ['login' => $this->ayesha['code'], 'password' => $plain, 'second_check' => '1111'])->assertStatus(302)->assertSessionHasErrors('login');
        $this->assertGuest('web');

        Carbon::setTestNow(now()->addMinutes((int) config('lab.portal_lock_minutes', 15) + 1));
        $this->guest()->post('/portal/login', ['login' => $this->ayesha['code'], 'password' => $plain, 'second_check' => '1111'])->assertRedirect();
        $this->assertAuthenticated('web');
        $this->assertSame(0, (int) $this->row($this->ayesha)->second_check_failures);
        $this->assertNull($this->row($this->ayesha)->locked_until);
    }

    public function test_one_patients_lock_does_not_touch_another_patients_login(): void
    {
        $plain = $this->asSystem(fn () => PatientPortalAccount::query()->withoutGlobalScopes()->findOrFail($this->ayesha['account']->id)->temp_password_enc);
        for ($i = 0; $i < (int) config('lab.portal_second_check_max', 5); $i++) {
            RateLimiter::clear('portal-login:'.sha1($this->ayesha['code'].'|127.0.0.1'));
            $this->guest()->post('/portal/login', ['login' => $this->ayesha['code'], 'password' => $plain, 'second_check' => '0000']);
        }
        $this->assertNotNull($this->row($this->ayesha)->locked_until);
        $this->assertNull($this->row($this->bilal)->locked_until);

        $bilalPlain = $this->asSystem(fn () => PatientPortalAccount::query()->withoutGlobalScopes()->findOrFail($this->bilal['account']->id)->temp_password_enc);
        $this->guest()->post('/portal/login', ['login' => $this->bilal['code'], 'password' => $bilalPlain, 'second_check' => '2222'])->assertRedirect();
        $this->assertAuthenticated('web');

        // and the second check of ONE patient never opens the other's account
        $this->guest()->post('/portal/login', ['login' => $this->ayesha['code'], 'password' => $plain, 'second_check' => '2222'])->assertSessionHasErrors();
        $this->assertGuest('web');
    }

    public function test_switching_a_login_off_while_the_patient_is_signed_in_stops_the_next_request_from_returning_data(): void
    {
        $this->signIn($this->ayesha);
        $this->getJson('/portal/reports')->assertOk()->assertJsonCount(1, 'data');

        $this->guest()->actingAs($this->lab['owner'])->patchJson("/patients/{$this->ayesha['patient']->id}/portal", ['active' => false])->assertOk();
        $this->assertFalse((bool) $this->row($this->ayesha)->is_active);

        // the old browser session (still carrying the portal token) comes back
        $user = $this->asSystem(fn () => User::query()->findOrFail($this->ayesha['account']->user_id));
        $this->guest()->actingAs($user);
        $res = $this->getJson('/portal/reports');
        $this->assertTrue(in_array($res->status(), [302, 401, 403], true) || ($res->status() === 200 && $res->json('data') === []), 'a disabled login gets no data: '.$res->getContent());
        $this->assertContains($this->get("/portal/reports/{$this->ayesha['report']->id}/pdf")->status(), [302, 401, 403, 404], 'no PDF for a disabled login');

        // and signing in afresh is refused
        $this->guest()->post('/portal/login', ['login' => $this->ayesha['code'], 'password' => self::OWN])->assertSessionHasErrors('login');
        $this->assertGuest('web');
    }

    public function test_staff_and_patient_logins_are_not_interchangeable(): void
    {
        $this->signIn($this->ayesha);
        $this->guest();

        // a patient code and password on the staff screen
        $this->post('/login', ['email' => $this->ayesha['code'].'@portal.invalid', 'password' => self::OWN])->assertSessionHasErrors();
        $this->assertGuest('web');
        // a staff e-mail and password on the patient screen
        $this->post('/portal/login', ['login' => $this->lab['owner']->email, 'password' => 'secret-password'])->assertSessionHasErrors('login');
        $this->assertGuest('web');

        // a signed-in patient reaches no staff screen or API
        $this->signIn($this->ayesha);
        foreach (['/dashboard', '/patients', '/orders', '/lab/patients', '/lab/orders', '/reports/list', '/accounting', "/reports/{$this->ayesha['report']->id}", "/reports/{$this->ayesha['report']->id}/pdf"] as $url) {
            $this->signIn($this->ayesha);
            $this->assertContains($this->getJson($url)->status(), [302, 401, 403, 404], "patient login must not reach {$url}");
        }
    }

    public function test_the_new_password_must_be_strong_different_and_proven_with_the_old_one(): void
    {
        $plain = $this->asSystem(fn () => PatientPortalAccount::query()->withoutGlobalScopes()->findOrFail($this->ayesha['account']->id)->temp_password_enc);
        $this->guest()->post('/portal/login', ['login' => $this->ayesha['code'], 'password' => $plain, 'second_check' => '1111'])->assertRedirect();

        $change = fn (array $b) => $this->put('/portal/password', $b);
        $change(['current_password' => 'wrong', 'password' => 'Brand-New-Passw0rd!', 'password_confirmation' => 'Brand-New-Passw0rd!'])->assertSessionHasErrors('current_password');
        $change(['current_password' => $plain, 'password' => $plain, 'password_confirmation' => $plain])->assertSessionHasErrors('password');
        $change(['current_password' => $plain, 'password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $change(['current_password' => $plain, 'password' => 'alllowercase12345', 'password_confirmation' => 'alllowercase12345'])->assertSessionHasErrors('password');
        $change(['current_password' => $plain, 'password' => 'Brand-New-Passw0rd!', 'password_confirmation' => 'Different-One-1!'])->assertSessionHasErrors('password');
        $this->assertTrue((bool) $this->row($this->ayesha)->must_change_password, 'nothing changed after the refused attempts');

        $change(['current_password' => $plain, 'password' => 'Brand-New-Passw0rd!', 'password_confirmation' => 'Brand-New-Passw0rd!'])->assertRedirect(route('portal.home'));
        $this->assertFalse((bool) $this->row($this->ayesha)->must_change_password);
        $this->assertNull($this->row($this->ayesha)->temp_password_enc, 'the printed password is gone for good');
        $this->guest()->post('/portal/login', ['login' => $this->ayesha['code'], 'password' => $plain])->assertSessionHasErrors('login');
    }
}
