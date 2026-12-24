<?php

namespace Tests\Support;

use App\Models\Party\Patient;
use App\Models\Party\Referrer;
use App\Models\Result\Report;
use App\Models\User;
use App\Services\Referrer\ReferrerPortalService;
use App\Services\Reports\ReportLifecycleService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Scenario: Lab A has two branches (MAIN, EAST). Dr Rana (doctor 1) referred three patients (two at MAIN, one at EAST); Dr Malik (rival) referred one;
 * lab B has its own doctor with a patient. Every doctor has the portal login issued the way staff do it.
 *
 * Requires BuildsReportFixtures + BuildsSplitFixtures in the using class.
 */
trait BuildsDoctorScenario
{
    /** @var array<string, mixed> */
    protected array $sc = [];

    protected function referrerFor(array $lab, string $code, string $name, array $attrs = []): Referrer
    {
        $id = $this->ins('referrers', $attrs + ['company_id' => $lab['company']->id, 'code' => $code, 'name' => $name, 'kind' => 'doctor', 'email' => strtolower($code).'@clinic.test', 'is_active' => true]);

        return $this->asSystem(fn () => Referrer::query()->findOrFail($id));
    }

    /** @return array{referrer: Referrer, login: string, password: string, user: User} */
    protected function loginFor(Referrer $r): array
    {
        $out = $this->asSystem(fn () => app(ReferrerPortalService::class)->issue($r));
        $this->asSystem(fn () => DB::table('users')->where('id', $out['user']->id)->update(['must_change_password' => false, 'temp_password_expires_at' => null]));
        $this->asSystem(fn () => DB::table('referrer_portal_accounts')->where('referrer_id', $r->id)->update(['must_change_password' => false, 'temp_password_expires_at' => null]));

        return ['referrer' => $r, 'login' => $out['login'], 'password' => $out['temp_password'], 'user' => $out['user']];
    }

    /** One visit of a patient for a doctor; released = report finalized and released. Returns order, report (or null). */
    protected function referredVisit(array $lab, Patient $p, Referrer $doc, array $o = [], bool $release = true): array
    {
        $x = $this->visit($lab, $p, $o);
        $this->asSystem(fn () => DB::table('orders')->where('id', $x['order']->id)->update(['referrer_id' => $doc->id]));
        $report = null;

        if ($release) {
            $report = $this->inLab($lab, fn () => app(ReportLifecycleService::class)->finalizeAll($x['order'], $lab['owner']), $o['branch'] ?? null)[0] ?? null;
        }

        return $x + ['report' => $report];
    }

    protected function scenario(): void
    {
        $a = $this->lab;
        // one report per visit here, so "one released report" means one visit; the split itself is tested in ReportSplitTest
        $this->setSplit($a, 'combined');
        $this->signatureProfile($a, $a['owner']);
        $east = $this->secondBranch($a);
        $rana = $this->referrerFor($a, 'DR-RANA', 'Dr Rana');
        $malik = $this->referrerFor($a, 'DR-MALIK', 'Dr Malik');
        $ranaLogin = $this->loginFor($rana);   // logins exist BEFORE any report is released, like in a running lab
        $malikLogin = $this->loginFor($malik);

        $p1 = $this->patientFor($a, ['name' => 'Ayesha Khan']);
        $p2 = $this->patientFor($a, ['name' => 'Bilal Ahmed', 'sex' => 'male']);
        $p3 = $this->patientFor($a, ['name' => 'Chaudhry Sana']);
        $p4 = $this->patientFor($a, ['name' => 'Dawood Rival', 'sex' => 'male']);

        $this->sc = [
            'rana' => $rana, 'malik' => $malik, 'east' => $east, 'p1' => $p1, 'p2' => $p2, 'p3' => $p3, 'p4' => $p4,
            'v1' => $this->referredVisit($a, $p1, $rana, ['order_no' => 'A-0001', 'radiology' => null]),
            'v2' => $this->referredVisit($a, $p2, $rana, ['order_no' => 'A-0002', 'radiology' => null, 'branch' => $east]),
            'v3' => $this->referredVisit($a, $p3, $rana, ['order_no' => 'A-0003', 'radiology' => null], false), // booked / in progress: no report
            'v4' => $this->referredVisit($a, $p4, $malik, ['order_no' => 'A-0004', 'radiology' => null]),
        ];
        $this->sc['rana_login'] = $ranaLogin;
        $this->sc['malik_login'] = $malikLogin;
    }

    protected function otherLab(): array
    {
        $b = $this->createLab('Other Lab');
        $this->signatureProfile($b, $b['owner']);
        $doc = $this->referrerFor($b, 'DR-B', 'Dr Bee');
        $p = $this->patientFor($b, ['name' => 'Bee Patient']);
        $v = $this->referredVisit($b, $p, $doc, ['order_no' => 'B-0001', 'radiology' => null]);

        return ['lab' => $b, 'doc' => $doc, 'visit' => $v, 'login' => $this->loginFor($doc)];
    }

    protected function signIn(array $cred): TestResponse
    {
        return $this->post('/doctor/login', ['login' => $cred['login'], 'password' => $cred['password']]);
    }

    protected function signOutClient(): void
    {
        $this->flushSession();
        Auth::guard('web')->forgetUser();
    }

    protected function reportOf(array $visit): Report
    {
        return $visit['report'];
    }
}
