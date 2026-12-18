<?php

namespace Tests\Support;

use App\Models\Catalog\Test;
use App\Models\Lab\Department;
use App\Models\Order\Order;
use App\Models\Party\Patient;
use App\Models\Result\Report;
use App\Models\User;
use App\Services\Reports\ReportLifecycleService;
use App\Services\Reports\ReportStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Synthetic lab data for the report tests: a patient, an order, approved results (raw inserts, so the workflow code is not under test here). */
trait BuildsReportFixtures
{
    /** Unique per process, so two orders built in one company can never collide on a department or test code. */
    private function nextFixtureCode(): int
    {
        static $n = 100;

        return $n++;
    }

    /**
     * An order with an approved CBC-like lab test (3 parameters + one heading) approved by $approver.
     *
     * @return array{order: Order, patient: Patient, item: string, test: Test, department: Department}
     */
    protected function orderWithApprovedCbc(array $lab, ?User $approver = null, array $patientAttrs = [], array $orderAttrs = []): array
    {
        $approver ??= $lab['owner'];
        $cid = $lab['company']->id;

        return $this->asSystem(function () use ($lab, $approver, $cid, $patientAttrs, $orderAttrs) {
            $patient = Patient::factory()->forBranch($lab['branch'])->create($patientAttrs + ['name' => 'Ayesha Khan', 'sex' => 'female', 'dob' => '1990-05-17']);
            $order = Order::factory()->forBranch($lab['branch'])->create($orderAttrs + ['patient_id' => $patient->id, 'order_no' => 'ORD-26-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT)]);
            $dept = Department::factory()->state(['company_id' => $cid])->create(['code' => 'HEM'.$this->nextFixtureCode(), 'name' => 'Hematology']);
            $test = Test::factory()->state(['company_id' => $cid, 'department_id' => $dept->id])->create(['name' => 'Complete Blood Count', 'code' => 'CBC'.$this->nextFixtureCode()]);
            $item = $this->ins('order_items', ['company_id' => $cid, 'order_id' => $order->id, 'item_type' => 'test', 'test_id' => $test->id, 'list_price' => 500, 'status' => 'approved']);

            $heading = $this->ins('test_parameters', ['company_id' => $cid, 'test_id' => $test->id, 'kind' => 'heading', 'code' => 'H1', 'name' => 'Hemoglobin', 'sort_order' => 1]);
            $rows = [
                ['code' => 'HB', 'name' => 'Hemoglobin (Hb)', 'sort' => 2, 'value' => '10.9', 'flag' => 'low', 'low' => 12, 'high' => 15, 'unit' => 'g/dL', 'parent' => $heading],
                ['code' => 'WBC', 'name' => 'Total WBC count', 'sort' => 3, 'value' => '17.9', 'flag' => 'critical_high', 'low' => 4, 'high' => 10, 'unit' => 'thou/cumm', 'parent' => null],
                ['code' => 'PLT', 'name' => 'Platelet count', 'sort' => 4, 'value' => '250', 'flag' => 'normal', 'low' => 150, 'high' => 410, 'unit' => 'thou/cumm', 'parent' => null],
            ];

            foreach ($rows as $r) {
                $pid = $this->ins('test_parameters', ['company_id' => $cid, 'test_id' => $test->id, 'parent_id' => $r['parent'], 'kind' => 'parameter', 'code' => $r['code'], 'name' => $r['name'], 'result_type' => 'numeric', 'decimals' => 1, 'sort_order' => $r['sort']]);
                $this->ins('results', [
                    'company_id' => $cid, 'order_item_id' => $item, 'parameter_id' => $pid, 'value_text' => $r['value'], 'value_numeric' => $r['value'], 'unit_snapshot' => $r['unit'],
                    'flag' => $r['flag'], 'ref_low' => $r['low'], 'ref_high' => $r['high'], 'status' => 'approved', 'entered_by' => $approver->id, 'entered_at' => now()->subHour(),
                    'verified_by' => $approver->id, 'verified_at' => now()->subMinutes(30), 'approved_by' => $approver->id, 'approved_at' => now()->subMinutes(10),
                    'critical_notified_to' => $r['flag'] === 'critical_high' ? 'Dr. Imran' : null, 'critical_notified_at' => $r['flag'] === 'critical_high' ? now()->subMinutes(15) : null,
                    'critical_notified_by' => $r['flag'] === 'critical_high' ? $approver->id : null,
                ]);
            }

            return ['order' => $order, 'patient' => $patient, 'item' => $item, 'test' => $test, 'department' => $dept];
        });
    }

    /**
     * A finalized (and, unless an unpaid invoice holds it, released) report for a fresh order.
     *
     * @return array{report: Report, order: Order, patient: Patient}
     */
    protected function finalReport(array $lab, bool $unpaid = false, array $patientAttrs = []): array
    {
        $this->signatureProfile($lab, $lab['owner']);
        $x = $this->orderWithApprovedCbc($lab, null, $patientAttrs);

        if ($unpaid) {
            $this->invoiceFor($lab, $x['order'], 1000);
        }

        $report = $this->inLab($lab, fn () => app(ReportLifecycleService::class)->finalize($x['order'], $lab['owner']));

        return ['report' => $report, 'order' => $x['order'], 'patient' => $x['patient']];
    }

    /** An issued invoice on the order with a balance (unpaid), or fully paid when $paid. */
    protected function invoiceFor(array $lab, Order $order, float $total = 1000, bool $paid = false): string
    {
        $cid = $lab['company']->id;

        return $this->asSystem(fn () => $this->ins('invoices', [
            'company_id' => $cid, 'branch_id' => $lab['branch']->id, 'invoice_no' => 'INV-'.Str::upper(Str::random(8)), 'order_id' => $order->id, 'patient_id' => $order->patient_id,
            'status' => $paid ? 'paid' : 'issued', 'issued_at' => now(), 'subtotal' => $total, 'amount_paid' => $paid ? $total : 0,
        ]));
    }

    /** Signature profile for a user (display name + qualification + registration), no image. */
    protected function signatureProfile(array $lab, User $user, array $attrs = []): string
    {
        $existing = $this->asSystem(fn () => DB::table('user_signatures')->where('user_id', $user->id)->value('id'));

        if ($existing !== null) {
            return $existing;
        }

        return $this->asSystem(fn () => $this->ins('user_signatures', $attrs + [
            'company_id' => $lab['company']->id, 'user_id' => $user->id, 'display_name' => 'Dr. Farhan Ahmed', 'qualification' => 'MBBS, FCPS (Pathology)',
            'designation' => 'Consultant Pathologist', 'registration_body' => 'PMDC', 'registration_no' => '28771-P',
        ]));
    }

    /** A small synthetic signature PNG (never a real signature). */
    protected function fakeSignaturePng(): string
    {
        $im = imagecreatetruecolor(240, 80);
        imagefilledrectangle($im, 0, 0, 240, 80, imagecolorallocate($im, 255, 255, 255));
        imagesetthickness($im, 3);
        imageline($im, 8, 60, 120, 14, imagecolorallocate($im, 0, 0, 120));
        imageline($im, 120, 14, 230, 60, imagecolorallocate($im, 0, 0, 120));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    /** Give the user's profile an image and switch the digital signature on, with the consent the user must have given himself. */
    protected function enableDigitalSignature(array $lab, User $user, bool $autoSign = true): string
    {
        $id = $this->signatureProfile($lab, $user);
        $stored = app(ReportStorage::class)->putAsset('c/all/signatures/'.$id.'.bin', $this->fakeSignaturePng(), encrypt: true);
        $this->asSystem(fn () => DB::table('user_signatures')->where('id', $id)->update([
            'signature_disk' => $stored['disk'], 'signature_path' => $stored['path'], 'signature_sha256' => $stored['sha256'], 'signature_source' => 'upload',
            'auto_sign_enabled' => $autoSign, 'consent_user_id' => $autoSign ? $user->id : null, 'consent_at' => $autoSign ? now() : null, 'consent_version' => $autoSign ? 1 : null,
        ]));

        return $id;
    }

    protected function pdfText(string $pdf): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rpt').'.pdf';
        file_put_contents($path, $pdf);
        $text = (string) shell_exec('pdftotext -layout '.escapeshellarg($path).' - 2>/dev/null');
        @unlink($path);

        return $text;
    }

    protected function pdfPages(string $pdf): int
    {
        return preg_match_all('#/Type\s*/Page[^s]#', $pdf);
    }

    protected function countRows(string $table, string $companyId): int
    {
        return (int) DB::table($table)->where('company_id', $companyId)->count();
    }
}
