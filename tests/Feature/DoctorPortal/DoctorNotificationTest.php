<?php

namespace Tests\Feature\DoctorPortal;

use App\Mail\ReferrerReportReadyMail;
use App\Models\Result\Report;
use App\Services\Reports\ReportLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsDoctorScenario;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/** Report-ready notices: in-app row + optional email, only where consent allows, never to another doctor, one per report. */
class DoctorNotificationTest extends TestCase
{
    use BuildsDoctorScenario, BuildsReportFixtures, BuildsSplitFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        config(['inertia.testing.ensure_pages_exist' => false]);
        Cache::flush();
        Mail::fake();
        $this->lab = $this->createLab('Notice Lab');
        $this->scenario();
    }

    private function notices(string $referrerId): array
    {
        return DB::table('referrer_portal_notifications')->where('referrer_id', $referrerId)->pluck('kind')->all();
    }

    public function test_each_released_report_notifies_only_its_own_doctor(): void
    {
        $this->assertSame(['report_ready', 'report_ready'], $this->notices($this->sc['rana']->id), 'two released reports of Dr Rana, none for the unreleased order');
        $this->assertSame(['report_ready'], $this->notices($this->sc['malik']->id));
    }

    public function test_email_carries_no_patient_data_and_goes_only_to_the_doctor(): void
    {
        Mail::assertSent(ReferrerReportReadyMail::class, fn ($m) => $m->hasTo('dr-rana@clinic.test'));
        Mail::assertNotSent(ReferrerReportReadyMail::class, fn ($m) => $m->hasTo('dr-malik@clinic.test') && str_contains(json_encode($m->content()), 'Ayesha'));

        foreach (Mail::sent(ReferrerReportReadyMail::class) as $m) {
            $html = $m->render();
            $this->assertStringNotContainsString('Ayesha', $html);
            $this->assertStringNotContainsString('Bilal', $html);
        }
    }

    public function test_a_denied_patient_produces_no_notice(): void
    {
        $p = $this->patientFor($this->lab, ['name' => 'Private Person', 'referrer_report_access' => 'deny']);
        $before = count($this->notices($this->sc['rana']->id));
        $this->referredVisit($this->lab, $p, $this->sc['rana'], ['radiology' => null]);

        $this->assertCount($before, $this->notices($this->sc['rana']->id));
    }

    public function test_a_disabled_doctor_gets_no_notice(): void
    {
        $this->asSystem(fn () => DB::table('referrer_portal_accounts')->where('referrer_id', $this->sc['malik']->id)->update(['is_active' => false]));
        $this->referredVisit($this->lab, $this->sc['p4'], $this->sc['malik'], ['radiology' => null, 'order_no' => 'A-0009']);

        $this->assertSame(['report_ready'], $this->notices($this->sc['malik']->id), 'still only the one from before the switch-off');
    }

    public function test_marking_notices_read_is_scoped_to_the_doctor(): void
    {
        $mine = DB::table('referrer_portal_notifications')->where('referrer_id', $this->sc['rana']->id)->value('id');
        $theirs = DB::table('referrer_portal_notifications')->where('referrer_id', $this->sc['malik']->id)->value('id');

        $this->post('/doctor/login', ['login' => $this->sc['rana_login']['login'], 'password' => $this->sc['rana_login']['password']]);
        $this->post("/doctor/notifications/{$theirs}/read")->assertNotFound();
        $this->assertNull(DB::table('referrer_portal_notifications')->where('id', $theirs)->value('read_at'));
        $this->post("/doctor/notifications/{$mine}/read")->assertRedirect();
        $this->assertNotNull(DB::table('referrer_portal_notifications')->where('id', $mine)->value('read_at'));
    }

    public function test_an_amended_report_notifies_again_and_the_old_version_is_no_longer_downloadable(): void
    {
        $old = $this->reportOf($this->sc['v1']);
        $new = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($this->sc['v1']['order'], $this->lab['owner'], ['amendment_reason' => 'Corrected value']))[0];
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->release($new, $this->lab['owner']));

        $this->assertContains('report_amended', $this->notices($this->sc['rana']->id));

        $this->post('/doctor/login', ['login' => $this->sc['rana_login']['login'], 'password' => $this->sc['rana_login']['password']]);
        $this->get("/doctor/reports/{$old->id}/pdf")->assertNotFound();
        $current = $new instanceof Report ? $new : $this->inLab($this->lab, fn () => Report::query()->where('order_id', $old->order_id)->where('status', 'final')->first());
        $this->get("/doctor/reports/{$current->id}/pdf")->assertOk();
    }
}
