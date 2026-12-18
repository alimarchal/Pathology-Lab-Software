<?php

namespace Tests\E2e\Support;

use App\Models\Order\Order;
use App\Models\User;
use App\Services\Feedback\FeedbackService;
use App\Services\Referrer\ReferrerPortalService;
use App\Services\Reports\ReportExtras;
use App\Services\Reports\ReportLifecycleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\BuildsDoctorScenario;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/**
 * NOT a real test: seeds the throwaway e2e database (run it with a phpunit config that points at that database, on a freshly migrated schema) with a
 * believable lab for tests/e2e/doctor-portal.mjs and writes the credentials to E2E_CREDS. Nothing is rolled back: the data stays for the browser.
 */
class DoctorPortalSeed extends TestCase
{
    use BuildsDoctorScenario, BuildsReportFixtures, BuildsSplitFixtures;

    protected array $lab;

    public function test_seed(): void
    {
        config(['filesystems.disks.'.config('lab.phi_disk', 'phi').'.root' => (string) getenv('E2E_PHI')]);
        $this->lab = $this->createLab('Al-Noor Diagnostics');
        $this->scenario();

        $cid = $this->lab['company']->id;
        $svc = app(ReportExtras::class);
        foreach (['range_bar', 'trend_chart', 'smart_page'] as $k) {
            $svc->put($cid, null, $k, true);
        }
        app(FeedbackService::class)->configure($cid, true, 14);

        // a diabetic patient referred by Dr Rana: six HbA1c / glucose results over two years in mixed units
        $cat = $this->splitCatalog($this->lab);
        [$a1c, $glu] = $this->asSystem(function () use ($cid, $cat) {
            $u = fn (string $c) => DB::table('units')->where('company_id', $cid)->where('code', $c)->value('id') ?? $this->ins('units', ['company_id' => $cid, 'code' => $c, 'name' => $c]);
            $p = fn (string $code, string $name, string $unit) => $this->ins('test_parameters', ['company_id' => $cid, 'test_id' => $cat['tests']['lft'], 'kind' => 'parameter', 'code' => $code, 'name' => $name, 'result_type' => 'numeric', 'decimals' => 1, 'sort_order' => 5, 'unit_id' => $u($unit)]);
            $this->ins('unit_conversions', ['company_id' => $cid, 'analyte_code' => 'HBA1C', 'conventional_unit_id' => $u('%'), 'si_unit_id' => $u('mmol/mol'), 'factor' => 10.929, 'offset_value' => -23.5, 'si_decimals' => 0]);
            $this->ins('unit_conversions', ['company_id' => $cid, 'analyte_code' => 'GLU', 'conventional_unit_id' => $u('mg/dL'), 'si_unit_id' => $u('mmol/L'), 'factor' => 0.0555, 'offset_value' => 0, 'si_decimals' => 1]);

            return [$p('HBA1C', 'HbA1c', '%'), $p('GLU', 'Glucose (random)', 'mg/dL')];
        });

        $hamid = $this->patientFor($this->lab, ['name' => 'Hamid Raza', 'sex' => 'male', 'dob' => '1968-03-02', 'phone' => '0300-5551234']);
        $this->asSystem(fn () => DB::table('patient_vitals')->insert(['id' => (string) Str::uuid7(), 'company_id' => $cid, 'patient_id' => $hamid->id, 'height_cm' => 172, 'weight_kg' => 88, 'measured_at' => now()->subDays(3)]));
        $last = null;

        foreach ([[700, 9.4, '%', 210, 'mg/dL'], [540, 73, 'mmol/mol', 9.9, 'mmol/L'], [380, 8.1, '%', 176, 'mg/dL'], [220, 60, 'mmol/mol', 8.2, 'mmol/L'], [90, 7.1, '%', 150, 'mg/dL'], [1, 6.8, '%', 128, 'mg/dL']] as [$days, $av, $au, $gv, $gu]) {
            $x = $this->visit($this->lab, $hamid, ['haematology' => null, 'chemistry' => null, 'radiology' => null, 'ordered_at' => now()->subDays($days)]);
            $this->asSystem(function () use ($x, $cid, $cat, $a1c, $glu, $days, $av, $au, $gv, $gu) {
                DB::table('orders')->where('id', $x['order']->id)->update(['referrer_id' => $this->sc['rana']->id]);
                $item = $this->ins('order_items', ['company_id' => $cid, 'order_id' => $x['order']->id, 'item_type' => 'test', 'test_id' => $cat['tests']['lft'], 'list_price' => 900, 'status' => 'approved']);
                $at = now()->subDays($days)->addMinutes(20);

                foreach ([[$a1c, $av, $au, 4.0, 5.6], [$glu, $gv, $gu, 70.0, 140.0]] as [$param, $value, $unit, $lo, $hi]) {
                    [$rl, $rh] = $unit === 'mmol/mol' ? [20.0, 38.0] : ($unit === 'mmol/L' ? [3.9, 7.8] : [$lo, $hi]);
                    $this->ins('results', [
                        'company_id' => $cid, 'order_item_id' => $item, 'parameter_id' => $param, 'value_text' => (string) $value, 'value_numeric' => $value, 'unit_snapshot' => $unit,
                        'flag' => $value < $rl ? 'low' : ($value > $rh ? 'high' : 'normal'), 'ref_low' => $rl, 'ref_high' => $rh, 'status' => 'approved',
                        'entered_by' => $this->lab['owner']->id, 'entered_at' => $at, 'verified_by' => $this->lab['owner']->id, 'verified_at' => $at, 'approved_by' => $this->lab['owner']->id, 'approved_at' => $at,
                    ]);
                }
            });
            $last = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($x['order'], $this->lab['owner']))[0];
        }

        // patient portal login for Hamid (so the trend screen can be seen from the patient side), password known, no forced change
        $issued = ['user' => $this->asSystem(fn () => User::query()->findOrFail(DB::table('patient_portal_accounts')->where('patient_id', $hamid->id)->value('user_id')))];
        $this->asSystem(function () use ($issued) {
            DB::table('users')->where('id', $issued['user']->id)->update(['password' => Hash::make('Patient-Pass-2026'), 'must_change_password' => false, 'temp_password_expires_at' => null]);
            DB::table('patient_portal_accounts')->where('user_id', $issued['user']->id)->update(['must_change_password' => false, 'temp_password_expires_at' => null, 'temp_password_enc' => null]);
        });

        // feedback links: one open, one already used, one expired
        $links = [];
        $orders = $this->asSystem(fn () => Order::query()->where('company_id', $cid)->orderBy('created_at')->limit(3)->get());
        foreach ($orders as $i => $o) {
            $links[] = $this->inLab($this->lab, fn () => app(FeedbackService::class)->linkFor($o->fresh(), 'link'))['url'];
        }
        app(FeedbackService::class)->submit(basename(parse_url($links[1], PHP_URL_PATH)), 5, 'Friendly staff, quick report.');
        app(FeedbackService::class)->submit(basename(parse_url($links[2], PHP_URL_PATH)), 2, 'Waited almost an hour at the counter.');
        $this->asSystem(fn () => DB::table('feedback_requests')->where('id', explode('.', basename(parse_url($links[2], PHP_URL_PATH)))[0])->update(['answered_at' => null]));
        DB::table('feedback_responses')->where('comment', 'like', 'Waited%')->update(['comment' => 'Waited almost an hour at the counter.']);

        $fresh = $this->referrerFor($this->lab, 'DR-FRESH', 'Dr Fresh');
        $freshIssued = $this->asSystem(fn () => app(ReferrerPortalService::class)->issue($fresh));

        file_put_contents((string) getenv('E2E_CREDS'), json_encode([
            'owner' => ['email' => $this->lab['owner']->email, 'password' => 'secret-password'],
            'rana' => ['login' => $this->sc['rana_login']['login'], 'password' => $this->sc['rana_login']['password']],
            'malik' => ['login' => $this->sc['malik_login']['login'], 'password' => $this->sc['malik_login']['password']],
            'fresh' => ['login' => $freshIssued['login'], 'password' => $freshIssued['temp_password']],
            'patient' => ['login' => explode('@', $issued['user']->email)[0], 'password' => 'Patient-Pass-2026', 'dob' => '02/03/1968', 'id' => $hamid->id, 'a1c' => $a1c],
            'feedback' => $links, 'rival_report' => $this->reportOf($this->sc['v4'])->id, 'own_report' => $this->reportOf($this->sc['v1'])->id, 'last_report' => $last->id,
        ], JSON_PRETTY_PRINT));

        $this->assertTrue(true);
    }
}
