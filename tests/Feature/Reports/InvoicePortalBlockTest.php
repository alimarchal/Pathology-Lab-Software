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

    public function test_sample_ids_print_only_when_the_lab_switch_is_on_and_a_sample_exists(): void
    {
        Storage::fake(config('lab.phi_disk', 'phi'));
        $lab = $this->createLab('Sample Ids Lab');
        [$x, $inv] = $this->invoiceWithItem($lab);
        $cid = $lab['company']->id;
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($lab['owner']);
        $print = fn () => $this->pdfText($this->get(route('print.invoice', ['invoice' => $inv]))->assertOk()->getContent());

        $this->asSystem(function () use ($lab, $x, $cid) {
            $st = $this->ins('sample_types', ['company_id' => $cid, 'code' => 'SER', 'name' => 'Serum']);
            $ct = $this->ins('containers', ['company_id' => $cid, 'code' => 'SST', 'name' => 'SST tube', 'cap_colour' => 'Gold']);
            $this->ins('samples', ['company_id' => $cid, 'order_id' => $x['order']->id, 'branch_id' => $lab['branch']->id, 'sample_type_id' => $st, 'container_id' => $ct, 'barcode' => 'SMP-998877', 'status' => 'collected', 'collected_at' => now()]);
        });

        // default off: nothing changes
        $this->assertStringNotContainsString('SMP-998877', $print());

        // switch on through the settings endpoint (settings.update, audited)
        $this->putJson('/settings/print-sample-ids', ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);
        $this->assertSame(1, DB::table('audit_logs')->where('company_id', $cid)->whereRaw("new_values->>'action' = ?", ['print_sample_ids_changed'])->count());
        $on = $print();
        $this->assertStringContainsString('SMP-998877', $on);
        $this->assertStringContainsString('SST tube', $on);
        $this->assertStringContainsString('Serum', $on);

        // on but nothing collected: no samples block
        $this->asSystem(fn () => DB::table('samples')->where('company_id', $cid)->delete());
        $this->assertStringNotContainsString('SAMPLES COLLECTED', strtoupper($print()));

        $this->putJson('/settings/print-sample-ids', ['enabled' => false])->assertOk();
    }
}
