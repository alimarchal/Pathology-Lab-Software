<?php

namespace Tests\Feature\DoctorPortal;

use App\Models\Result\Report;
use App\Models\User;
use App\Services\Reports\ReportLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsDoctorScenario;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/**
 * What a referring doctor may and may not see of a report (held, draft, superseded, cancelled), when the case changes hands, when the login is
 * switched off or goes idle, and what the order list tells about the patient. Scenario: see BuildsDoctorScenario (Dr Rana, rival Dr Malik, other lab).
 */
class DoctorPortalVisibilityTest extends TestCase
{
    use BuildsDoctorScenario, BuildsReportFixtures, BuildsSplitFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        config(['inertia.testing.ensure_pages_exist' => false]);
        Cache::flush();
        $this->lab = $this->createLab('Doctor Visibility Lab');
        $this->scenario();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function orders(string $url = '/doctor/orders'): Collection
    {
        $props = $this->get($url)->assertOk()->viewData('page')['props'];

        return collect($props['orders']['data'] ?? $props['orders'] ?? []);
    }

    private function in(array $cred): void
    {
        $this->signIn($cred)->assertRedirect();
    }

    private function out(): void
    {
        $this->flushSession();
        $this->app['auth']->guard('web')->forgetUser();
    }

    public function test_a_report_held_for_payment_is_not_offered_or_downloadable_until_the_lab_releases_it(): void
    {
        $p = $this->patientFor($this->lab, ['name' => 'Held Patient']);
        $visit = $this->referredVisit($this->lab, $p, $this->sc['rana'], ['order_no' => 'A-0100', 'radiology' => null], false);
        $this->invoiceFor($this->lab, $visit['order'], 1000);
        $report = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($visit['order'], $this->lab['owner']))[0];
        $this->assertNull($report->fresh()->released_at, 'the unpaid visit is held');

        $this->in($this->sc['rana_login']);
        $row = $this->orders()->firstWhere('order_no', 'A-0100');
        $this->assertNotSame('ready', $row['stage'], 'a held report does not make the visit look finished');
        $this->assertSame([], $row['reports'] ?? []);
        $this->get("/doctor/reports/{$report->id}/pdf")->assertNotFound();

        $this->asSystem(fn () => DB::table('reports')->where('id', $report->id)->update(['released_at' => now()]));
        $this->assertSame('ready', $this->orders()->firstWhere('order_no', 'A-0100')['stage']);
        $this->get("/doctor/reports/{$report->id}/pdf")->assertOk();
    }

    public function test_draft_superseded_and_cancelled_versions_are_never_listed_or_served_and_only_the_current_one_is(): void
    {
        $order = $this->sc['v1']['order'];
        $current = $this->reportOf($this->sc['v1']);
        $cid = $this->lab['company']->id;
        $mk = fn (string $status, int $version, ?string $releasedAt) => $this->asSystem(fn () => $this->ins('reports', ['company_id' => $cid, 'order_id' => $order->id, 'version' => $version, 'status' => $status, 'released_at' => $releasedAt, 'report_no' => "OLD-{$status}-{$version}"]));
        // the current final is version 1; give the history other states (version numbers do not matter to the doctor)
        $draft = $mk('draft', 7, null);
        $superseded = $mk('superseded', 8, now()->subDay()->toDateTimeString());
        $cancelled = $mk('cancelled', 9, now()->subDay()->toDateTimeString());

        $this->in($this->sc['rana_login']);
        foreach ([$draft, $superseded, $cancelled] as $id) {
            $this->get("/doctor/reports/{$id}/pdf")->assertNotFound();
        }
        $listed = collect($this->orders()->firstWhere('order_no', 'A-0001')['reports'])->pluck('id')->all();
        $this->assertSame([$current->id], $listed);
        $this->get("/doctor/reports/{$current->id}/pdf")->assertOk();
    }

    public function test_when_the_case_is_handed_to_another_doctor_the_access_moves_with_it(): void
    {
        $rep = $this->reportOf($this->sc['v1']);
        $this->in($this->sc['rana_login']);
        $this->get("/doctor/reports/{$rep->id}/pdf")->assertOk();
        $this->assertContains('A-0001', $this->orders()->pluck('order_no')->all());
        $this->post('/doctor/logout');
        $this->out();

        $this->asSystem(fn () => DB::table('orders')->where('id', $this->sc['v1']['order']->id)->update(['referrer_id' => $this->sc['malik']->id]));

        $this->in($this->sc['rana_login']);
        $this->get("/doctor/reports/{$rep->id}/pdf")->assertNotFound();
        $this->assertNotContains('A-0001', $this->orders()->pluck('order_no')->all());
        $this->post('/doctor/logout');
        $this->out();

        $this->in($this->sc['malik_login']);
        $this->get("/doctor/reports/{$rep->id}/pdf")->assertOk();
        $this->assertEqualsCanonicalizing(['A-0001', 'A-0004'], $this->orders()->pluck('order_no')->all());
    }

    public function test_search_treats_wildcards_and_sql_as_plain_text(): void
    {
        $this->in($this->sc['rana_login']);
        foreach (['%', '_', '%%', "' OR 1=1 --", '\\', 'A-000_', '%A-0004%'] as $q) {
            $this->assertSame([], $this->orders('/doctor/orders?q='.rawurlencode($q))->pluck('order_no')->all(), "search for [{$q}] matches nothing");
        }
        $this->assertSame(['A-0001'], $this->orders('/doctor/orders?q=A-0001')->pluck('order_no')->all());
        $this->assertSame(['A-0001'], $this->orders('/doctor/orders?q='.rawurlencode('ayesha'))->pluck('order_no')->all(), 'case-insensitive');
        $this->get('/doctor/orders?stage=bogus')->assertSessionHasErrors('stage');
        $this->assertEqualsCanonicalizing(['A-0001', 'A-0002'], $this->orders('/doctor/orders?stage=ready')->pluck('order_no')->all());
    }

    public function test_the_order_list_gives_the_doctor_no_contact_details_of_the_patient(): void
    {
        $this->asSystem(fn () => DB::table('patients')->where('id', $this->sc['p1']->id)->update(['phone' => '03001230099', 'cnic' => '35202-9998887-1', 'email' => 'ayesha.private@example.test', 'address' => '12 Secret Street']));
        $this->in($this->sc['rana_login']);
        $json = $this->get('/doctor/orders')->assertOk()->getContent();

        foreach (['03001230099', '35202-9998887-1', 'ayesha.private@example.test', '12 Secret Street'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertStringContainsString('Ayesha Khan', $json, 'the name itself is what the doctor is entitled to');
        $this->assertStringNotContainsString('Dawood Rival', $json);
    }

    public function test_one_doctor_cannot_mark_or_clear_another_doctors_notices(): void
    {
        $cid = $this->lab['company']->id;
        $ra = $this->reportOf($this->sc['v1']);
        $rm = $this->reportOf($this->sc['v4']);
        // releasing a report already told its doctor: one unread notice each
        $mine = DB::table('referrer_portal_notifications')->where('referrer_id', $this->sc['rana']->id)->where('report_id', $ra->id)->value('id');
        $theirs = DB::table('referrer_portal_notifications')->where('referrer_id', $this->sc['malik']->id)->where('report_id', $rm->id)->value('id');
        $this->assertNotNull($mine);
        $this->assertNotNull($theirs);
        unset($cid);

        $this->in($this->sc['rana_login']);
        $this->post("/doctor/notifications/{$theirs}/read")->assertNotFound();
        $this->post('/doctor/notifications/not-a-uuid/read')->assertNotFound();
        $this->post('/doctor/notifications/read')->assertRedirect();

        $this->assertNotNull(DB::table('referrer_portal_notifications')->where('id', $mine)->value('read_at'));
        $this->assertNull(DB::table('referrer_portal_notifications')->where('id', $theirs)->value('read_at'), '"mark all read" only reaches the doctor\'s own notices');
        // opening the rival's report is refused and does not clear the rival's notice either
        $this->get("/doctor/reports/{$rm->id}/pdf")->assertNotFound();
        $this->assertNull(DB::table('referrer_portal_notifications')->where('id', $theirs)->value('read_at'));
    }

    public function test_switching_the_login_off_closes_every_door_at_once_and_switching_it_on_does_not_revive_the_old_session(): void
    {
        $rep = $this->reportOf($this->sc['v1']);
        $this->in($this->sc['rana_login']);
        $this->get("/doctor/reports/{$rep->id}/pdf")->assertOk();

        // the lab switches the login off (a different browser), then the doctor's old browser tab comes back with its old session
        $session = $this->app['session']->all();
        $this->out();
        $this->actingAs($this->lab['owner'])->patchJson("/admin/api/referrers/{$this->sc['rana']->id}/portal", ['active' => false])->assertOk();
        $this->flushSession();
        $this->app['session']->replace($session);
        $this->actingAs(User::query()->withoutGlobalScopes()->findOrFail($this->sc['rana_login']['user']->id));

        foreach (["/doctor/reports/{$rep->id}/pdf", '/doctor/orders', '/doctor'] as $url) {
            $this->assertContains($this->get($url)->status(), [302, 401, 403], "{$url} is closed for a switched-off login");
        }
        $this->out();
        $this->signIn($this->sc['rana_login'])->assertSessionHasErrors('login');
        $this->assertGuest();

        $this->out();
        $this->actingAs($this->lab['owner'])->patchJson("/admin/api/referrers/{$this->sc['rana']->id}/portal", ['active' => true])->assertOk();
        $this->out();
        $this->app['auth']->forgetGuards();
        $this->in($this->sc['rana_login']);
        $this->get("/doctor/reports/{$rep->id}/pdf")->assertOk();
    }

    public function test_a_doctor_session_idle_past_the_window_is_ended_and_the_slot_is_free_for_the_next_sign_in(): void
    {
        $this->in($this->sc['rana_login']);
        $this->get('/doctor/orders')->assertOk();

        DB::table('referrer_portal_accounts')->where('referrer_id', $this->sc['rana']->id)->update(['session_seen_at' => now()->subMinutes(240)]);
        $this->get('/doctor/orders')->assertRedirect(route('doctor.login'));
        $this->assertGuest();
        $this->assertNull(DB::table('referrer_portal_accounts')->where('referrer_id', $this->sc['rana']->id)->value('session_hash'));

        $this->out();
        $this->in($this->sc['rana_login']);
        $this->get('/doctor/orders')->assertOk();
    }

    public function test_a_password_reset_by_staff_kills_the_old_password_and_forces_a_new_one(): void
    {
        $old = $this->sc['rana_login'];
        $res = $this->actingAs($this->lab['owner'])->postJson("/admin/api/referrers/{$this->sc['rana']->id}/portal/reset")->assertOk();
        $new = $res->json('temp_password');
        $this->assertNotEmpty($new);
        $this->out();

        $this->signIn($old)->assertSessionHasErrors('login');
        $this->assertGuest();
        $this->post('/doctor/login', ['login' => $old['login'], 'password' => $new])->assertRedirect();
        $this->get('/doctor/orders')->assertRedirect(route('doctor.password'));
    }

    public function test_a_doctor_of_one_lab_cannot_open_a_report_id_of_a_lab_that_shares_the_doctors_code(): void
    {
        $other = $this->otherLab();
        // the rival lab's doctor has the same code as nobody here, so give Dr Bee the very same referrer code as Dr Rana
        $this->asSystem(fn () => DB::table('referrers')->where('id', $other['doc']->id)->update(['code' => 'DR-RANA', 'name' => 'Dr Rana']));

        $this->in($this->sc['rana_login']);
        $this->get('/doctor/reports/'.$other['visit']['report']->id.'/pdf')->assertNotFound();
        $this->assertNotContains('B-0001', $this->orders()->pluck('order_no')->all());
    }
}
