<?php

namespace Tests\Feature\Reports;

use App\Models\Party\Patient;
use App\Services\PatientPortalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\DecodesPdfQr;
use Tests\TestCase;

/** The invoice and the receipt carry the patient's online-access QR, login ID and (while unused) the temporary password. */
class InvoicePortalBlockTest extends TestCase
{
    use BuildsReportFixtures, DecodesPdfQr, RefreshDatabase;

    private function invoiceWithItem(array $lab): array
    {
        $x = $this->orderWithApprovedCbc($lab);
        $inv = $this->invoiceFor($lab, $x['order'], 1500);
        $this->asSystem(fn () => $this->ins('invoice_items', ['company_id' => $lab['company']->id, 'invoice_id' => $inv, 'description' => 'Complete Blood Count', 'quantity' => 1, 'unit_price' => 1500]));

        return [$x, $inv];
    }

    public function test_invoice_and_receipt_show_login_temporary_password_and_a_qr(): void
    {
        Storage::fake(config('lab.phi_disk', 'phi'));
        $lab = $this->createLab('Invoice Portal Lab');
        [$x, $inv] = $this->invoiceWithItem($lab);
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($lab['owner']);

        $invoice = $this->get(route('print.invoice', ['invoice' => $inv]))->assertOk()->getContent();
        $text = $this->pdfText($invoice);

        $block = $this->inLab($lab, fn () => app(PatientPortalService::class)->printBlock(Patient::query()->findOrFail($x['patient']->id)));
        $this->assertSame('temp', $block['state']);
        $this->assertStringContainsString('Online access to your reports', $text);
        $this->assertStringContainsString($block['login'], $text);
        $this->assertStringContainsString($block['password'], $text);

        $receipt = $this->pdfText($this->get(route('print.receipt', ['invoice_id' => $inv]))->assertOk()->getContent());
        $this->assertStringContainsString($block['login'], $receipt);
        $this->assertStringContainsString($block['password'], $receipt);

        // the QR is vector: rasterise and decode it, it must open the portal
        $decoded = $this->qrPayloads($invoice);
        $this->assertNotEmpty($decoded, 'the invoice carries a scannable portal QR');
        $this->assertStringContainsString((string) $block['url'], $decoded[0]);
    }

    public function test_switch_off_prints_no_login_on_the_invoice(): void
    {
        Storage::fake(config('lab.phi_disk', 'phi'));
        $lab = $this->createLab('Invoice Portal Off Lab');
        [, $inv] = $this->invoiceWithItem($lab);
        $this->asSystem(fn () => $this->ins('settings', ['company_id' => $lab['company']->id, 'group' => 'invoices', 'key' => 'invoices.print_portal_credentials', 'value' => json_encode(false)]));
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($lab['owner']);

        $text = $this->pdfText($this->get(route('print.invoice', ['invoice' => $inv]))->assertOk()->getContent());

        $this->assertStringNotContainsString('Online access to your reports', $text);
        $this->assertSame(0, DB::table('patient_portal_accounts')->where('company_id', $lab['company']->id)->count());
    }
}
