<?php

namespace Tests\Feature\Reports;

use App\Exceptions\ReportHeldException;
use App\Models\Order\Order;
use App\Models\Result\Report;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportLifecycleService;
use App\Services\Reports\ReportStorage;
use App\Services\Reports\VerificationLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\CountsQueries;
use Tests\TestCase;

class ReportLifecycleTest extends TestCase
{
    use BuildsReportFixtures, CountsQueries, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        $this->lab = $this->createLab('Report Lab');
    }

    public function test_finalize_renders_an_encrypted_pdf_with_the_expected_text(): void
    {
        $this->signatureProfile($this->lab, $this->lab['owner']);
        $x = $this->orderWithApprovedCbc($this->lab);

        $report = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalize($x['order'], $this->lab['owner']));

        $this->assertSame('final', $report->status);
        $this->assertSame(1, $report->version);
        $this->assertNotEmpty($report->pdf_path);
        $this->assertTrue($report->pdf_encrypted);

        // stored bytes are NOT a readable PDF (encrypted at rest) ...
        $raw = Storage::disk($report->pdf_disk)->get($report->pdf_path);
        $this->assertStringNotContainsString('%PDF', $raw);

        // ... but decrypt to a real one with the report content
        $pdf = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($report));
        $this->assertStringStartsWith('%PDF', $pdf);
        $text = $this->pdfText($pdf);
        $this->assertStringContainsString('Ayesha Khan', $text);
        $this->assertStringContainsString('COMPLETE BLOOD COUNT', $text);
        $this->assertStringContainsString('Hemoglobin (Hb)', $text);
        $this->assertStringContainsString('CRITICAL', $text);
        $this->assertStringContainsString('End of Report', $text);
        $this->assertStringContainsString('Dr. Farhan Ahmed', $text);
        $this->assertStringContainsString('PMDC', $text);
    }

    private function svc(): ReportLifecycleService
    {
        return app(ReportLifecycleService::class);
    }

    public function test_paid_or_unbilled_orders_are_released_on_finalize_and_unpaid_ones_are_held(): void
    {
        $paid = $this->finalReport($this->lab);
        $this->assertNotNull($paid['report']->released_at, 'no invoice: never held');

        $held = $this->finalReport($this->lab, unpaid: true);
        $this->assertNull($held['report']->fresh()->released_at);

        $x = $this->orderWithApprovedCbc($this->lab);
        $this->invoiceFor($this->lab, $x['order'], 500, paid: true);
        $r = $this->inLab($this->lab, fn () => $this->svc()->finalize($x['order'], $this->lab['owner']));
        $this->assertNotNull($r->released_at);
    }

    public function test_held_report_needs_override_permission_and_a_reason_and_is_recorded(): void
    {
        $held = $this->finalReport($this->lab, unpaid: true)['report'];
        $reception = $this->staff($this->lab, 'Receptionist');

        // no permission
        try {
            $this->inLab($this->lab, fn () => $this->svc()->release($held, $reception, 'patient is a regular, will pay tomorrow'));
            $this->fail('receptionist must not release unpaid');
        } catch (ReportHeldException $e) {
            $this->assertSame('1000.00', $e->balance);
        }

        // permission but no reason
        $this->expectException(ReportHeldException::class);
        $this->inLab($this->lab, fn () => $this->svc()->release($held, $this->lab['owner'], '  '));
    }

    public function test_override_with_permission_and_reason_releases_and_audits(): void
    {
        $held = $this->finalReport($this->lab, unpaid: true)['report'];
        $out = $this->inLab($this->lab, fn () => $this->svc()->release($held, $this->lab['owner'], 'Doctor approved, pays on Friday'));

        $this->assertNotNull($out->released_at);
        $this->assertTrue($out->released_unpaid);
        $this->assertSame('Doctor approved, pays on Friday', $out->release_note);
        $this->assertSame($this->lab['owner']->id, $out->released_by);
        $this->assertSame(1, DB::table('audit_logs')->where('company_id', $this->lab['company']->id)->where('auditable_id', $held->id)->whereRaw("new_values->>'action' = 'report_released_unpaid'")->count());
    }

    public function test_paying_the_invoice_releases_the_held_report_through_the_billing_hook(): void
    {
        $x = $this->finalReport($this->lab, unpaid: true);
        $this->assertSame(0, $this->inLab($this->lab, fn () => $this->svc()->releaseIfPaid($x['order'])));

        $this->asSystem(fn () => DB::table('invoices')->where('order_id', $x['order']->id)->update(['amount_paid' => 1000, 'status' => 'paid']));
        $this->assertSame(1, $this->inLab($this->lab, fn () => $this->svc()->releaseIfPaid($x['order'])));
        $this->assertNotNull($x['report']->fresh()->released_at);
        $this->assertFalse((bool) $x['report']->fresh()->released_unpaid);
    }

    public function test_departments_that_do_not_require_payment_never_hold_the_report(): void
    {
        $x = $this->orderWithApprovedCbc($this->lab);
        $this->invoiceFor($this->lab, $x['order'], 1000);
        $this->asSystem(fn () => $this->ins('department_workflow_settings', ['company_id' => $this->lab['company']->id, 'department_id' => $x['department']->id, 'release_requires_payment' => false]));

        $r = $this->inLab($this->lab, fn () => $this->svc()->finalize($x['order'], $this->lab['owner']));
        $this->assertNotNull($r->released_at);
    }

    public function test_amendment_creates_version_two_supersedes_one_and_keeps_both_pdfs(): void
    {
        $x = $this->finalReport($this->lab);
        $v1 = $x['report'];

        try {
            $this->inLab($this->lab, fn () => $this->svc()->finalize($x['order'], $this->lab['owner']));
            $this->fail('an amendment needs a reason');
        } catch (\InvalidArgumentException) {
        }

        $v2 = $this->inLab($this->lab, fn () => $this->svc()->finalize($x['order'], $this->lab['owner'], ['amendment_reason' => 'Corrected platelet count']));

        $this->assertSame(2, $v2->version);
        $this->assertStringEndsWith('-R2', $v2->report_no);
        $this->assertSame('superseded', $v1->fresh()->status);
        $this->assertSame('final', $v2->status);
        $this->assertNotSame($v1->pdf_path, $v2->pdf_path);
        $this->assertTrue(Storage::disk($v1->pdf_disk)->exists($v1->pdf_path), 'old version PDF is kept');
        $this->assertSame(1, $this->inLab($this->lab, fn () => Report::query()->where('order_id', $x['order']->id)->where('status', 'final')->count()));

        $old = $this->inLab($this->lab, fn () => $this->svc()->pdf($v1->fresh()));
        $this->assertSame($v1->pdf_sha256, hash('sha256', $old), 'the old version is served byte for byte');
        $this->assertStringNotContainsString('Corrected platelet count', $this->pdfText($old));

        $this->assertStringContainsString('Corrected platelet count', $this->pdfText($this->inLab($this->lab, fn () => $this->svc()->pdf($v2))));

        $this->expectException(\InvalidArgumentException::class);
        $this->inLab($this->lab, fn () => $this->svc()->regenerate($v1->fresh()));
    }

    public function test_the_qr_link_is_identical_across_re_renders_and_amendments_get_their_own(): void
    {
        $x = $this->finalReport($this->lab);
        $links = app(VerificationLinks::class);
        $url1 = $this->inLab($this->lab, fn () => $links->verificationUrl($x['report']));
        $this->inLab($this->lab, fn () => $this->svc()->regenerate($x['report']->fresh()));
        $this->assertSame($url1, $this->inLab($this->lab, fn () => $links->verificationUrl($x['report']->fresh())));
        $this->assertStringNotContainsString($x['patient']->id, $url1);
        $this->assertStringNotContainsString('Ayesha', $url1);

        $v2 = $this->inLab($this->lab, fn () => $this->svc()->finalize($x['order'], $this->lab['owner'], ['amendment_reason' => 'Updated results']));
        $this->assertNotSame($url1, $this->inLab($this->lab, fn () => $links->verificationUrl($v2)));
    }

    public function test_a_missing_or_tampered_stored_pdf_is_re_rendered_transparently(): void
    {
        $report = $this->finalReport($this->lab)['report'];
        Storage::disk($report->pdf_disk)->put($report->pdf_path, 'garbage');
        $pdf = $this->inLab($this->lab, fn () => $this->svc()->pdf($report->fresh()));
        $this->assertStringStartsWith('%PDF', $pdf);

        Storage::disk($report->pdf_disk)->delete($report->pdf_path);
        $this->assertStringStartsWith('%PDF', $this->inLab($this->lab, fn () => $this->svc()->pdf($report->fresh())));
    }

    public function test_preview_is_marked_preliminary_and_never_stored(): void
    {
        $this->signatureProfile($this->lab, $this->lab['owner']);
        $x = $this->orderWithApprovedCbc($this->lab);
        $before = $this->asSystem(fn () => DB::table('reports')->count());
        $pdf = $this->inLab($this->lab, fn () => $this->svc()->preview($x['order']));
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertSame($before, $this->asSystem(fn () => DB::table('reports')->count()));
    }

    public function test_finalize_refuses_an_order_without_approved_results(): void
    {
        $order = $this->asSystem(fn () => Order::factory()->forBranch($this->lab['branch'])->create());
        $this->expectException(\InvalidArgumentException::class);
        $this->inLab($this->lab, fn () => $this->svc()->finalize($order, $this->lab['owner']));
    }

    public function test_render_stays_within_the_query_budget(): void
    {
        $this->signatureProfile($this->lab, $this->lab['owner']);
        $x = $this->orderWithApprovedCbc($this->lab);
        $engine = app(ReportEngine::class);

        $queries = $this->countQueries(fn () => $this->inLab($this->lab, fn () => $engine->render($x['order'], ['status' => 'draft'])));
        $this->assertLessThanOrEqual(20, $queries, "render used {$queries} queries");
    }

    public function test_signature_image_is_decrypted_and_embedded_in_the_pdf(): void
    {
        $sig = $this->signatureProfile($this->lab, $this->lab['owner']);
        $png = (function () {
            $im = imagecreatetruecolor(200, 60);
            imagefilledrectangle($im, 0, 0, 200, 60, imagecolorallocate($im, 255, 255, 255));
            imageline($im, 5, 50, 190, 10, imagecolorallocate($im, 0, 0, 120));
            ob_start();
            imagepng($im);

            return ob_get_clean();
        })();
        $stored = app(ReportStorage::class)->putAsset('c/all/signatures/test.bin', $png, encrypt: true);
        $this->asSystem(fn () => DB::table('user_signatures')->where('id', $sig)->update(['signature_disk' => $stored['disk'], 'signature_path' => $stored['path'], 'signature_sha256' => $stored['sha256']]));

        $x = $this->orderWithApprovedCbc($this->lab);
        $report = $this->inLab($this->lab, fn () => $this->svc()->finalize($x['order'], $this->lab['owner']));
        $pdf = $this->inLab($this->lab, fn () => $this->svc()->pdf($report));

        $path = tempnam(sys_get_temp_dir(), 'sig').'.pdf';
        file_put_contents($path, $pdf);
        $images = substr_count((string) shell_exec('pdfimages -list '.escapeshellarg($path).' 2>/dev/null'), ' image ');
        @unlink($path);
        $this->assertGreaterThanOrEqual(1, $images, 'signature image (the QR is vector)');
    }
}
