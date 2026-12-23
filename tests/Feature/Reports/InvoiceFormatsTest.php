<?php

namespace Tests\Feature\Reports;

use App\Models\Platform\UserPreference;
use App\Services\Reports\Print\DocumentPrinter;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\DecodesPdfQr;
use Tests\TestCase;

/** Invoice / receipt in thermal 80 mm, A5 and A4, colour and mono: page sizes, pagination, Urdu, QR, portal block, format fallbacks, permissions, tenancy. */
class InvoiceFormatsTest extends TestCase
{
    use BuildsReportFixtures, DecodesPdfQr, RefreshDatabase;

    /** @return array<string, mixed> */
    private function data(int $lines = 6, array $over = []): array
    {
        $items = [];
        $sub = 0;

        for ($i = 1; $i <= $lines; $i++) {
            $items[] = ['description' => 'Test number '.$i, 'code' => 'T'.$i, 'qty' => 1, 'unit_price' => 500, 'discount' => 0, 'total' => 500];
            $sub += 500;
        }

        return $over + [
            'lab' => ['name' => 'Format Lab', 'address' => 'Main Road, Muzaffarabad', 'phone' => '0300-0000000', 'email' => '', 'tax_no' => null], 'look' => ['accent' => '#0B5FA5', 'logo' => null],
            'invoice_no' => 'INV-FMT-1', 'date' => '19-Dec-2026', 'time' => '10:30', 'status' => 'issued',
            'patient' => ['name' => 'Ayesha Khan', 'mrn' => 'MRN-1', 'phone' => '0300-1111111', 'sex' => 'Female', 'age' => '34y'], 'order_no' => 'ORD-1', 'referrer' => 'Dr Sample', 'ready_at' => '19-Dec-2026 17:00', 'methods' => [],
            'items' => $items, 'subtotal' => $sub, 'discount' => 0, 'tax' => 0, 'total' => $sub, 'paid' => 0, 'balance' => $sub, 'notes' => '',
            'portal' => ['state' => 'temp', 'url' => 'https://lab.example.test/portal/login', 'login' => 'AK-4512', 'password' => 'Xk7p-Q2mR', 'expires_at' => '2026-12-26'], 'qr_url' => 'https://lab.example.test/portal/login',
        ];
    }

    /** @return array{pages: int, w: float, h: float} */
    private function info(string $pdf): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'inf').'.pdf';
        file_put_contents($tmp, $pdf);
        $out = (string) shell_exec('pdfinfo '.escapeshellarg($tmp).' 2>/dev/null');
        @unlink($tmp);
        preg_match('/Pages:\s+(\d+)/', $out, $p);
        preg_match('/Page size:\s+([\d.]+) x ([\d.]+) pts/', $out, $s);

        return ['pages' => (int) $p[1], 'w' => (float) $s[1], 'h' => (float) $s[2]];
    }

    public function test_every_format_renders_a_pdf_of_the_right_size_in_colour_and_mono(): void
    {
        $printer = app(DocumentPrinter::class);

        foreach ([false, true] as $mono) {
            $t = $this->info($printer->invoice($this->data(), 'thermal', $mono)['pdf']);
            $this->assertEqualsWithDelta(226.77, $t['w'], 0.5, 'thermal is 80 mm wide');
            $this->assertSame(1, $t['pages']);

            $a5 = $this->info($printer->invoice($this->data(), 'a5', $mono)['pdf']);
            $this->assertEqualsWithDelta(419.5, $a5['w'], 0.6);
            $this->assertEqualsWithDelta(595.3, $a5['h'], 0.6);

            $a4 = $this->info($printer->invoice($this->data(), 'a4', $mono)['pdf']);
            $this->assertEqualsWithDelta(595.3, $a4['w'], 0.6);
            $this->assertEqualsWithDelta(841.9, $a4['h'], 0.6);
        }
    }

    public function test_a_six_line_invoice_fits_one_a5_page_and_a_long_one_continues_with_a_repeated_header(): void
    {
        $printer = app(DocumentPrinter::class);
        $short = $printer->invoice($this->data(6), 'a5');
        $this->assertSame(1, $this->info($short['pdf'])['pages']);

        $long = $printer->invoice($this->data(30, ['invoice_no' => 'INV-LONG-9']), 'a5')['pdf'];
        $this->assertSame(2, $this->info($long)['pages']);

        $tmp = tempnam(sys_get_temp_dir(), 'lng').'.pdf';
        file_put_contents($tmp, $long);
        $page2 = (string) shell_exec('pdftotext -f 2 -l 2 -layout '.escapeshellarg($tmp).' - 2>/dev/null');
        @unlink($tmp);
        $this->assertStringContainsString('INV-LONG-9', $page2, 'page 2 repeats the invoice number in its header');
        $this->assertStringContainsString('continued', $page2);
        $this->assertStringContainsString('TEST / SERVICE', strtoupper($page2), 'the column header repeats');
        $this->assertStringContainsString('Page 2 of 2', $page2);
    }

    public function test_urdu_patient_and_test_names_render_with_an_urdu_font(): void
    {
        $d = $this->data(2);
        $d['patient']['name'] = 'عائشہ خان';
        $d['items'][0]['description'] = 'خون کا مکمل معائنہ';
        $tmp = tempnam(sys_get_temp_dir(), 'urd').'.pdf';
        file_put_contents($tmp, app(DocumentPrinter::class)->invoice($d, 'a5')['pdf']);
        $fonts = (string) shell_exec('pdffonts '.escapeshellarg($tmp).' 2>/dev/null');
        @unlink($tmp);

        $this->assertMatchesRegularExpression('/Lateef|Nastaliq|Amiri|Naskh|Noto/i', $fonts);
        $this->assertGreaterThanOrEqual(2, substr_count(strtolower($fonts), 'urdu') + substr_count(strtolower($fonts), 'lateef'), 'an Urdu face is embedded');
    }

    public function test_the_qr_is_scannable_in_every_format_and_opens_the_portal(): void
    {
        $printer = app(DocumentPrinter::class);

        foreach (['thermal', 'a5', 'a4'] as $f) {
            foreach ([false, true] as $mono) {
                $decoded = $this->qrPayloads($printer->invoice($this->data(3), $f, $mono)['pdf']);
                $this->assertNotEmpty($decoded, "$f ".($mono ? 'mono' : 'colour').' carries a scannable QR');
                $this->assertSame('https://lab.example.test/portal/login', $decoded[0]);
            }
        }
    }

    public function test_portal_block_rules_hold_in_every_format(): void
    {
        $printer = app(DocumentPrinter::class);

        foreach (['thermal', 'a5', 'a4'] as $f) {
            $tmp = fn (array $d) => preg_replace('/\s+/', ' ', $this->pdfText($printer->invoice($d, $f)['pdf']));

            $temp = $tmp($this->data(3));
            $this->assertStringContainsString('Online access to your reports', $temp);
            $this->assertStringContainsString('Xk7p-Q2mR', $temp);
            $this->assertStringContainsString('AK-4512', $temp);

            $own = $tmp($this->data(3, ['portal' => ['state' => 'own', 'url' => 'https://lab.example.test/portal/login', 'login' => 'AK-4512', 'password' => null, 'expires_at' => null]]));
            $this->assertStringContainsString('AK-4512', $own);
            $this->assertStringNotContainsString('Xk7p-Q2mR', $own, "$f never prints a password once the patient has their own");
            $this->assertStringContainsString('own password', $own);

            $off = $tmp($this->data(3, ['portal' => null]));
            $this->assertStringNotContainsString('Online access', $off);
        }
    }

    public function test_status_stamp_and_totals_follow_the_balance(): void
    {
        $printer = app(DocumentPrinter::class);
        $paid = $this->pdfText($printer->invoice($this->data(2, ['paid' => 1000, 'balance' => 0, 'status' => 'paid', 'methods' => ['Cash']]), 'a5')['pdf']);
        $due = $this->pdfText($printer->invoice($this->data(2), 'a5')['pdf']);
        $part = $this->pdfText($printer->invoice($this->data(2, ['paid' => 400, 'balance' => 600]), 'thermal')['pdf']);

        $this->assertStringContainsString('PAID', $paid);
        $this->assertStringContainsString('DUE', $due);
        $this->assertStringContainsString('PARTIAL', $part);
    }

    /** @return array{0: array<string, mixed>, 1: string} */
    private function lab(string $name, bool $withItem = true): array
    {
        Storage::fake(config('lab.phi_disk', 'phi'));
        $lab = $this->createLab($name);
        $x = $this->orderWithApprovedCbc($lab);
        $inv = $this->invoiceFor($lab, $x['order'], 1500);

        if ($withItem) {
            $this->asSystem(fn () => $this->ins('invoice_items', ['company_id' => $lab['company']->id, 'invoice_id' => $inv, 'description' => 'Complete Blood Count', 'quantity' => 1, 'unit_price' => 1500]));
        }

        return [$lab, $inv];
    }

    private function signIn($user): static
    {
        $this->flushSession();
        Auth::forgetGuards();
        app()->forgetInstance(CurrentTenant::class);

        return $this->actingAs($user);
    }

    public function test_the_endpoints_honour_format_validation_preference_lab_default_and_fallback(): void
    {
        [$lab, $inv] = $this->lab('Endpoint Format Lab');
        $this->signIn($lab['owner']);
        $url = route('print.invoice', ['invoice' => $inv]);

        // fallback: no preference, no lab default -> A4
        $r = $this->get($url)->assertOk();
        $this->assertEqualsWithDelta(595.3, $this->info($r->getContent())['w'], 0.6);

        // explicit format wins
        $this->assertEqualsWithDelta(419.5, $this->info($this->get($url.'?format=a5')->getContent())['w'], 0.6);
        $this->assertEqualsWithDelta(226.8, $this->info($this->get($url.'?format=thermal')->getContent())['w'], 0.6);

        // bad values are refused
        $this->getJson($url.'?format=letter')->assertStatus(422);
        $this->getJson($url.'?colour_mode=sepia')->assertStatus(422);

        // lab default
        $this->putJson('/print/default-format', ['format' => 'a5'])->assertOk();
        $this->assertEqualsWithDelta(419.5, $this->info($this->get($url)->getContent())['w'], 0.6);
        $this->putJson('/print/default-format', ['format' => 'zz'])->assertStatus(422);

        // the person's own choice beats the lab default
        $this->putJson('/account/preferences', ['print_format' => 'thermal'])->assertOk();
        $this->assertSame('thermal', DB::table('user_preferences')->where('user_id', $lab['owner']->id)->value(DB::raw("data->>'print_format'")));
        $this->assertEqualsWithDelta(226.8, $this->info($this->get($url)->getContent())['w'], 0.6);
        $this->putJson('/account/preferences', ['print_format' => 'folio'])->assertStatus(422);
        $this->getJson('/print/options?kind=invoice')->assertOk()->assertJsonPath('format', 'thermal')->assertJsonPath('colour_mode', 'colour');

        // receipt: thermal unless asked otherwise, same formats on paper
        $this->assertEqualsWithDelta(226.8, $this->info($this->get(route('print.receipt', ['invoice_id' => $inv]))->getContent())['w'], 0.6);
        $this->assertEqualsWithDelta(595.3, $this->info($this->get(route('print.receipt', ['invoice_id' => $inv, 'format' => 'a4']))->getContent())['w'], 0.6);

        // download flag
        $this->get($url.'?download=1')->assertHeader('content-disposition', 'attachment; filename="'.DB::table('invoices')->where('id', $inv)->value('invoice_no').'.pdf"');
    }

    public function test_landscape_paper_and_a_58_mm_roll(): void
    {
        [$lab, $inv] = $this->lab('Paper Lab');
        $this->signIn($lab['owner']);
        $url = route('print.invoice', ['invoice' => $inv]);
        $width = fn (string $q = '') => $this->info($this->get($url.$q)->assertOk()->getContent())['w'];

        $this->assertEqualsWithDelta(841.9, $width('?format=a4&orientation=landscape'), 0.6);
        $this->assertEqualsWithDelta(595.3, $width('?format=a5&orientation=landscape'), 0.6);
        $this->getJson($url.'?orientation=sideways')->assertStatus(422);

        // lab defaults, and an explicit choice still wins
        $this->putJson('/settings/printing', ['orientation' => 'landscape', 'thermal_width' => 58])->assertOk();
        $this->assertEqualsWithDelta(841.9, $width('?format=a4'), 0.6);
        $this->assertEqualsWithDelta(595.3, $width('?format=a4&orientation=portrait'), 0.6);
        $this->assertEqualsWithDelta(164.4, $width('?format=thermal'), 0.6);
        $this->assertEqualsWithDelta(164.4, $this->info($this->get(route('print.receipt', ['invoice_id' => $inv]))->assertOk()->getContent())['w'], 0.6);
    }

    public function test_colour_mode_explicit_wins_then_for_print_uses_the_lab_default_and_electronic_copies_stay_colour(): void
    {
        [$lab, $inv] = $this->lab('Mono Default Lab');
        $this->signIn($lab['owner']);
        $url = route('print.invoice', ['invoice' => $inv, 'format' => 'a5']);
        $this->asSystem(fn () => $this->ins('settings', ['company_id' => $lab['company']->id, 'group' => 'print', 'key' => 'print.colour_mode', 'value' => json_encode('mono')]));

        $colours = fn (string $q) => (int) trim((string) $this->pdfColours($this->get($url.$q)->getContent()));
        $this->assertSame(0, $colours('&for=print'), 'Print follows the lab mono default');
        $this->assertGreaterThan(0, $colours(''), 'a plain request stays colour');
        $this->assertGreaterThan(0, $colours('&for=download'), 'downloads stay colour');
        $this->assertGreaterThan(0, $colours('&for=print&colour_mode=colour'), 'explicit wins over the lab default');
        $this->assertSame(0, $colours('&colour_mode=mono'));
    }

    /** Number of pixels with real colour (not grey) on page 1 at low resolution. */
    private function pdfColours(string $pdf): int
    {
        $base = tempnam(sys_get_temp_dir(), 'col');
        file_put_contents($base.'.pdf', $pdf);
        shell_exec('pdftoppm -r 40 -f 1 -l 1 '.escapeshellarg($base.'.pdf').' '.escapeshellarg($base).' 2>/dev/null');
        $n = 0;

        foreach (glob($base.'-*.ppm') ?: [] as $ppm) {
            $raw = (string) file_get_contents($ppm);
            $body = substr($raw, (int) strlen(implode("\n", array_slice(explode("\n", $raw), 0, 3))) + 1);

            for ($i = 0, $len = strlen($body) - 2; $i < $len; $i += 3) {
                if (abs(ord($body[$i]) - ord($body[$i + 1])) > 24 || abs(ord($body[$i + 1]) - ord($body[$i + 2])) > 24) {
                    $n++;
                }
            }
            @unlink($ppm);
        }

        @unlink($base.'.pdf');
        @unlink($base);

        return $n;
    }

    public function test_permission_and_tenant_isolation(): void
    {
        [$lab, $inv] = $this->lab('Perm Format Lab');
        [$other, $otherInv] = $this->lab('Other Format Lab');

        // a role without invoices.print is refused on every print route
        $tech = $this->staff($lab, 'Phlebotomist');
        $this->signIn($tech);
        $this->get(route('print.invoice', ['invoice' => $inv, 'format' => 'a5']))->assertForbidden();
        $this->get(route('print.receipt', ['invoice_id' => $inv]))->assertForbidden();
        $this->getJson('/print/options')->assertForbidden();
        $this->putJson('/print/default-format', ['format' => 'a4'])->assertForbidden();

        // another lab's invoice does not exist for this lab
        $this->signIn($lab['owner']);
        $this->get(route('print.invoice', ['invoice' => $otherInv]))->assertNotFound();
        $this->get(route('print.receipt', ['invoice_id' => $otherInv]))->assertNotFound();

        // and the print is audited with its format
        $this->get(route('print.invoice', ['invoice' => $inv, 'format' => 'a5', 'colour_mode' => 'mono']))->assertOk();
        $audit = DB::table('audit_logs')->where('company_id', $lab['company']->id)->whereRaw("new_values->>'action' = 'invoice_printed'")->latest('created_at')->first();
        $this->assertNotNull($audit);
        $this->assertSame('a5', json_decode($audit->new_values, true)['format']);
    }

    public function test_user_preferences_row_is_per_user(): void
    {
        [$lab] = $this->lab('Pref Row Lab', false);
        $this->signIn($lab['owner'])->putJson('/account/preferences', ['print_format' => 'a5'])->assertOk()->assertJsonPath('data.print_format', 'a5');
        $this->assertSame(1, UserPreference::query()->withoutGlobalScopes()->where('user_id', $lab['owner']->id)->count());
    }

    public function test_paid_partial_and_sample_sections_render_in_every_format(): void
    {
        $printer = app(DocumentPrinter::class);
        $pay = ['date' => '19-Dec-2026', 'method' => 'Cash', 'receipt_no' => 'RCT-26-000045', 'amount' => 1000, 'by' => 'Sana'];
        $samples = [['type' => 'Serum', 'tube' => 'SST (Gold)', 'barcode' => '260012345679']];

        foreach (['thermal', 'a5', 'a4'] as $f) {
            $paid = preg_replace('/\s+/', ' ', $this->pdfText($printer->invoice($this->data(2, ['status' => 'paid', 'paid' => 1000, 'balance' => 0, 'paid_on' => '19-Dec-2026', 'payments' => [$pay], 'samples' => $samples]), $f)['pdf']));
            $this->assertStringContainsString('Paid in full on 19-Dec-2026', $paid, $f);
            $this->assertStringContainsString('RCT-26-000045', $paid, $f);
            $this->assertStringContainsString('260012345679', $paid, "$f lists the tube barcode");
            $this->assertStringContainsString('SST (Gold)', $paid, $f);

            $part = preg_replace('/\s+/', ' ', $this->pdfText($printer->invoice($this->data(2, ['paid' => 400, 'balance' => 600, 'payments' => [['amount' => 400] + $pay]]), $f)['pdf']));
            $this->assertStringContainsString('PARTIAL', $part, $f);
            $this->assertStringNotContainsString('Paid in full', $part, $f);
            $this->assertStringNotContainsString('260012345679', $part, "$f: no samples given, none printed");

            $void = preg_replace('/\s+/', ' ', $this->pdfText($printer->invoice($this->data(2, ['status' => 'void']), $f)['pdf']));
            $this->assertStringContainsString('VOID', $void, $f);
            $this->assertStringNotContainsString('Xk7p-Q2mR', $void, "$f: no credentials on a void invoice");
        }
    }

    public function test_long_names_and_a_full_info_strip_still_fit_one_a4_and_one_a5_page(): void
    {
        $d = $this->data(6, ['referrer' => 'Dr. Muhammad Muzaffar Hussain Abbasi (Consultant Pathologist)', 'patient' => ['name' => 'Muhammad Abdul Rehman Siddiqui-Khan Jr.', 'mrn' => 'MRN-1', 'phone' => '0300-1111111', 'sex' => 'Male', 'age' => '41y']]);

        foreach (['a4', 'a5'] as $f) {
            $this->assertSame(1, $this->info(app(DocumentPrinter::class)->invoice($d, $f)['pdf'])['pages'], $f);
        }
    }
}
