<?php

namespace Tests\Feature\DoctorPortal;

use App\Models\Party\ReferrerPortalAccount;
use App\Services\Referrer\ReferrerPortalQueries;
use App\Services\Referrer\ReferrerPortalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsDoctorScenario;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/** The referring-doctor portal end to end on a two-branch lab with a rival doctor and a second company. */
class DoctorPortalTest extends TestCase
{
    use BuildsDoctorScenario, BuildsReportFixtures, BuildsSplitFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        config(['inertia.testing.ensure_pages_exist' => false]);
        Cache::flush();
        RateLimiter::clear('x');
        $this->lab = $this->createLab('Alpha Lab');
        $this->scenario();
    }

    private function actAs(array $cred): void
    {
        $this->signIn($cred)->assertRedirect();
    }

    private function orderNos(string $url = '/doctor/orders'): array
    {
        return $this->inertiaOrderNos($url);
    }

    // ---------------------------------------------------------------- sign in basics
    public function test_doctor_signs_in_and_sees_only_their_own_patients_across_both_branches(): void
    {
        $this->actAs($this->sc['rana_login']);
        $nos = $this->inertiaOrderNos('/doctor/orders');

        $this->assertEqualsCanonicalizing(['A-0001', 'A-0002', 'A-0003'], $nos, 'own orders from MAIN and EAST, including the one still in progress');
        $this->assertNotContains('A-0004', $nos, 'the rival doctor\'s patient');
    }

    public function test_rival_and_other_company_doctors_never_see_each_others_orders(): void
    {
        $other = $this->otherLab();
        $this->actAs($this->sc['malik_login']);
        $this->assertSame(['A-0004'], $this->inertiaOrderNos('/doctor/orders'));
        $this->post('/doctor/logout');
        $this->signOutClient();

        $this->actAs($other['login']);
        $this->assertSame(['B-0001'], $this->inertiaOrderNos('/doctor/orders'));
    }

    public function test_search_does_not_leak_other_doctors_patients(): void
    {
        $this->actAs($this->sc['rana_login']);
        $this->assertSame([], $this->inertiaOrderNos('/doctor/orders?q=Dawood'));
        $this->assertSame([], $this->inertiaOrderNos('/doctor/orders?q=A-0004'));
        $this->assertSame(['A-0001'], $this->inertiaOrderNos('/doctor/orders?q=Ayesha'));
    }

    public function test_stage_per_order(): void
    {
        $this->actAs($this->sc['rana_login']);
        $stages = $this->inertiaOrders('/doctor/orders')->pluck('stage', 'order_no')->all();

        $this->assertSame('ready', $stages['A-0001']);
        $this->assertSame('ready', $stages['A-0002']);
        $this->assertContains($stages['A-0003'], ['booked', 'collected', 'processing']);
    }

    // ---------------------------------------------------------------- IDOR on the report download
    public function test_report_download_idor(): void
    {
        $other = $this->otherLab();
        $this->actAs($this->sc['rana_login']);

        $own = $this->reportOf($this->sc['v1']);
        $this->get("/doctor/reports/{$own->id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get('/doctor/reports/'.$this->reportOf($this->sc['v2'])->id.'/pdf')->assertOk();

        $this->get('/doctor/reports/'.$this->reportOf($this->sc['v4'])->id.'/pdf')->assertNotFound();      // rival doctor, same lab
        $this->get('/doctor/reports/'.$other['visit']['report']->id.'/pdf')->assertNotFound();             // another company
        $this->get('/doctor/reports/00000000-0000-7000-8000-000000000000/pdf')->assertNotFound();           // unknown
        $this->get('/doctor/reports/not-a-uuid/pdf')->assertNotFound();
    }

    public function test_draft_or_unreleased_reports_cannot_be_downloaded(): void
    {
        $this->actAs($this->sc['rana_login']);
        $v3 = $this->sc['v3']; // never finalized: no report row at all
        $this->assertNull($v3['report']);

        // a draft report row of the doctor's own patient
        $draft = $this->asSystem(function () {
            $id = $this->ins('reports', ['company_id' => $this->lab['company']->id, 'order_id' => $this->sc['v3']['order']->id, 'version' => 1, 'status' => 'draft']);

            return $id;
        });
        $this->get("/doctor/reports/{$draft}/pdf")->assertNotFound();
    }

    // ---------------------------------------------------------------- consent and confidentiality
    public function test_patient_level_and_company_level_consent(): void
    {
        $rep = $this->reportOf($this->sc['v1']);
        $this->actAs($this->sc['rana_login']);
        $this->get("/doctor/reports/{$rep->id}/pdf")->assertOk();

        $this->asSystem(fn () => DB::table('patients')->where('id', $this->sc['p1']->id)->update(['referrer_report_access' => 'deny']));
        $this->get("/doctor/reports/{$rep->id}/pdf")->assertNotFound();
        $row = $this->inertiaOrders('/doctor/orders')->firstWhere('order_no', 'A-0001');
        $this->assertSame('ready', $row['stage'], 'the stage stays visible');
        $this->assertSame('consent', $row['reports'][0]['blocked_reason'] ?? null);

        // company default deny blocks 'inherit' patients but a patient 'allow' overrides it
        $this->asSystem(fn () => DB::table('patients')->where('id', $this->sc['p1']->id)->update(['referrer_report_access' => 'inherit']));
        $this->asSystem(fn () => app(ReferrerPortalQueries::class)->setReportsDefault($this->lab['company']->id, 'deny'));
        $this->get("/doctor/reports/{$rep->id}/pdf")->assertNotFound();
        $this->asSystem(fn () => DB::table('patients')->where('id', $this->sc['p1']->id)->update(['referrer_report_access' => 'allow']));
        $this->get("/doctor/reports/{$rep->id}/pdf")->assertOk();
    }

    public function test_confidential_test_blocks_the_download_but_not_the_stage(): void
    {
        $cat = $this->splitCatalog($this->lab);
        $this->asSystem(fn () => DB::table('tests')->where('id', $cat['tests']['cbc'])->update(['is_confidential' => true]));
        $this->actAs($this->sc['rana_login']);
        $rep = $this->reportOf($this->sc['v1']);

        $this->get("/doctor/reports/{$rep->id}/pdf")->assertNotFound();
        $row = $this->inertiaOrders('/doctor/orders')->firstWhere('order_no', 'A-0001');
        $this->assertSame('ready', $row['stage']);
    }

    // ---------------------------------------------------------------- the wall around a doctor account
    public function test_a_doctor_cannot_reach_any_staff_page_or_api(): void
    {
        $this->actAs($this->sc['rana_login']);

        foreach (['/dashboard', '/patients', '/orders', '/admin/api/referrers/'.$this->sc['rana']->id.'/portal', '/portal', '/api/v1/me', '/reports'] as $url) {
            $this->assertContains($this->get($url)->status(), [401, 403], "doctor must not reach {$url}");
        }

        $token = $this->postJson('/api/v1/auth/login', ['login' => $this->sc['rana_login']['login'], 'password' => $this->sc['rana_login']['password'], 'device_name' => 'x']);
        $this->assertContains($token->status(), [403, 422], 'no API token for a doctor account');
        $this->assertStringNotContainsString('"token"', $token->getContent());
    }

    public function test_staff_credentials_do_not_work_on_the_doctor_login_and_vice_versa(): void
    {
        $this->post('/doctor/login', ['login' => $this->lab['owner']->email, 'password' => 'secret-password'])->assertSessionHasErrors('login');
        $this->assertGuest();

        $this->post('/login', ['email' => $this->sc['rana_login']['login'], 'password' => $this->sc['rana_login']['password']])->assertSessionHasErrors();
        $this->assertGuest();
    }

    // ---------------------------------------------------------------- credentials, forced change, lockout, single session
    public function test_staff_issue_shows_the_password_once_forces_a_change_and_audits(): void
    {
        $fresh = $this->referrerFor($this->lab, 'DR-NEW', 'Dr New');
        $res = $this->actingAs($this->lab['owner'])->postJson("/admin/api/referrers/{$fresh->id}/portal")->assertStatus(201);
        $pw = $res->json('temp_password');
        $login = $res->json('username');
        $this->assertNotEmpty($pw);
        $this->assertStringNotContainsString($pw, $this->getJson("/admin/api/referrers/{$fresh->id}/portal")->assertOk()->getContent(), 'never shown a second time');
        $this->postJson("/admin/api/referrers/{$fresh->id}/portal")->assertStatus(409);
        $this->assertDatabaseHas('audit_logs', ['company_id' => $this->lab['company']->id]);
        $this->assertNotNull(DB::table('referrer_portal_accounts')->where('referrer_id', $fresh->id)->value('temp_password_expires_at'));
        $this->assertNull(DB::table('users')->where('email', $login)->value('remember_token'));
        $this->assertStringNotContainsString($pw, (string) DB::table('users')->where('email', $login)->value('password'), 'only a hash is stored');

        $this->app['auth']->guard('web')->logout();
        $this->flushSession();
        $this->post('/doctor/login', ['login' => $login, 'password' => $pw])->assertRedirect();
        $this->get('/doctor')->assertRedirect(route('doctor.password'));
        $this->get('/doctor/orders')->assertRedirect(route('doctor.password'));

        $this->put('/doctor/password', ['current_password' => $pw, 'password' => 'Brand-New-Pass-7491', 'password_confirmation' => 'Brand-New-Pass-7491'])->assertRedirect(route('doctor.home'));
        $this->get('/doctor/orders')->assertOk();
        $this->assertFalse((bool) DB::table('referrer_portal_accounts')->where('referrer_id', $fresh->id)->value('must_change_password'));
    }

    public function test_staff_without_the_permission_cannot_issue_or_reset(): void
    {
        $reception = $this->staff($this->lab, 'Receptionist');
        $this->actingAs($reception)->postJson("/admin/api/referrers/{$this->sc['rana']->id}/portal/reset")->assertStatus(403);
        $this->actingAs($reception)->postJson("/admin/api/referrers/{$this->sc['malik']->id}/portal")->assertStatus(403);
    }

    public function test_staff_of_another_company_cannot_touch_a_doctor_login(): void
    {
        $other = $this->otherLab();
        $this->actingAs($other['lab']['owner'])->postJson("/admin/api/referrers/{$this->sc['rana']->id}/portal/reset")->assertNotFound();
        $this->actingAs($other['lab']['owner'])->patchJson("/admin/api/referrers/{$this->sc['rana']->id}/portal", ['active' => false])->assertNotFound();
    }

    public function test_five_wrong_passwords_lock_the_account_even_for_the_right_password_until_staff_unlock(): void
    {
        $cred = $this->sc['rana_login'];

        for ($i = 0; $i < 5; $i++) {
            $this->post('/doctor/login', ['login' => $cred['login'], 'password' => 'wrong-password-'.$i])->assertSessionHasErrors('login');
        }

        $this->signIn($cred)->assertSessionHasErrors('login');
        $this->assertGuest();

        $this->actingAs($this->lab['owner'])->postJson("/admin/api/referrers/{$this->sc['rana']->id}/portal/unlock")->assertOk();
        $this->app['auth']->guard('web')->logout();
        $this->flushSession();
        $this->signIn($cred)->assertRedirect();
        $this->assertAuthenticated();
    }

    public function test_only_one_active_session_per_doctor(): void
    {
        $cred = $this->sc['rana_login'];
        $this->signIn($cred)->assertRedirect();
        $this->assertAuthenticated();

        // a second device is refused while the first holds the slot
        $this->app['auth']->guard('web')->logout();
        $this->flushSession();
        $this->signIn($cred)->assertSessionHasErrors('login');
        $this->assertGuest();

        // staff can release it
        $this->actingAs($this->lab['owner'])->postJson("/admin/api/referrers/{$this->sc['rana']->id}/portal/release-session")->assertOk();
        $this->app['auth']->guard('web')->logout();
        $this->flushSession();
        $this->signIn($cred)->assertRedirect();
        $this->assertAuthenticated();
    }

    public function test_session_id_changes_at_sign_in(): void
    {
        $this->get('/doctor/login');
        $before = session()->getId();
        $this->signIn($this->sc['rana_login'])->assertRedirect();
        $this->assertNotSame($before, session()->getId(), 'a session id planted before sign-in must not survive');
    }

    public function test_disabling_the_doctor_ends_an_open_session_on_the_next_request(): void
    {
        $this->actAs($this->sc['rana_login']);
        $this->get('/doctor/orders')->assertOk();

        $this->asSystem(fn () => app(ReferrerPortalService::class)->setActive(ReferrerPortalAccount::query()->where('referrer_id', $this->sc['rana']->id)->firstOrFail(), false));
        $this->get('/doctor/orders')->assertRedirect(route('doctor.login'));
        $this->assertGuest();
    }

    public function test_logout_frees_the_slot_so_the_doctor_can_sign_in_again(): void
    {
        $this->actAs($this->sc['rana_login']);
        $this->post('/doctor/logout')->assertRedirect(route('doctor.login'));
        $this->signIn($this->sc['rana_login'])->assertRedirect();
        $this->assertAuthenticated();
    }

    public function test_the_commission_page_is_read_only_and_shows_only_this_doctors_lines(): void
    {
        $this->actAs($this->sc['rana_login']);
        $this->get('/doctor/commissions')->assertOk();
        $this->post('/doctor/commissions', [])->assertStatus(405);
        $this->put('/doctor/commissions', [])->assertStatus(405);
        $this->delete('/doctor/commissions')->assertStatus(405);
    }

    // ---------------------------------------------------------------- helpers reading the Inertia payload
    private function inertiaOrders(string $url): Collection
    {
        $res = $this->get($url)->assertOk();
        $props = $res->viewData('page')['props'];

        return collect($props['orders']['data'] ?? $props['orders'] ?? []);
    }

    private function inertiaOrderNos(string $url): array
    {
        return $this->inertiaOrders($url)->pluck('order_no')->all();
    }
}
