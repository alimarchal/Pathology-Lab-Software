<?php

namespace Tests\Feature\Reports;

use App\Exceptions\ReportHeldException;
use App\Models\Catalog\Test;
use App\Models\Result\Report;
use App\Models\Result\ReportDelivery;
use App\Models\User;
use App\Services\Reports\Delivery\ReportDeliveryService;
use App\Services\Reports\ReportLifecycleService;
use App\Services\Reports\Split\ReportGrouper;
use App\Services\Reports\VerificationLinks;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/** Addendum 21.2: combined | by_department | per_test, company / branch / department overrides, one final per (order, group). */
class ReportSplitTest extends TestCase
{
    use BuildsReportFixtures, BuildsSplitFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        Cache::flush();
        $this->lab = $this->createLab('Split Lab');
    }

    private function as(User $user): static
    {
        $this->flushSession();
        Auth::forgetGuards();
        app()->forgetInstance(CurrentTenant::class);

        return $this->actingAs($user);
    }

    private function finals(string $orderId): Collection
    {
        return $this->asSystem(fn () => Report::query()->withoutGlobalScopes()->where('order_id', $orderId)->where('status', 'final')->orderBy('report_no')->get());
    }

    private function finalizeAll($x, ?User $by = null, array $opts = []): array
    {
        return $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($x['order'], $by ?? $this->lab['owner'], $opts));
    }

    public function test_per_test_is_the_built_in_default_one_report_per_ordered_test(): void
    {
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['radiology' => null]);
        $this->assertSame('per_test', ReportGrouper::DEFAULT_MODE);
        $this->assertSame('per_test', $this->asSystem(fn () => app(ReportGrouper::class)->settings($this->lab['company']->id, null)[0]));
        $reports = $this->finalizeAll($x);

        $this->assertCount(2, $reports);
        $this->assertEqualsCanonicalizing(['MAIN-'.$x['order']->order_no.'-CBC', 'MAIN-'.$x['order']->order_no.'-LFT'], array_map(fn ($r) => $r->report_no, $reports));
        $this->assertEqualsCanonicalizing(['item:'.$x['items']['cbc'], 'item:'.$x['items']['lft']], array_map(fn ($r) => $r->group_key, $reports));

        foreach ($reports as $r) {
            $this->assertCount(1, $this->asSystem(fn () => DB::table('report_items')->where('report_id', $r->id)->get()), 'each report carries exactly its own test');
        }
    }

    public function test_a_three_test_order_gives_three_reports_with_distinct_numbers_qr_pdf_and_signers(): void
    {
        $x = $this->visit($this->lab, $this->patientFor($this->lab));
        $reports = $this->finalizeAll($x);

        $this->assertCount(3, $reports);
        $this->assertCount(3, array_unique(array_map(fn ($r) => $r->report_no, $reports)));
        $this->assertCount(3, array_unique(array_map(fn ($r) => $r->verify_token_id, $reports)), 'each report has its own QR');
        $this->assertCount(3, array_unique(array_map(fn ($r) => $r->pdf_path, $reports)), 'each report has its own PDF');
        $this->assertCount(3, $this->asSystem(fn () => DB::table('report_signers')->whereIn('report_id', array_map(fn ($r) => $r->id, $reports))->get()->groupBy('report_id')));

        $cbc = collect($reports)->firstWhere('group_label', 'Complete Blood Count');
        $text = $this->pdfText($this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($cbc)));
        $this->assertStringContainsString('Hemoglobin (Hb)', $text);
        $this->assertStringNotContainsString('ALT (SGPT)', $text, 'another test never prints on this report');
        $this->assertStringNotContainsString('ULTRASOUND', $text);
    }

    public function test_one_invoice_one_online_access_login_for_a_split_order(): void
    {
        $x = $this->visit($this->lab, $this->patientFor($this->lab));
        $invoice = $this->invoiceFor($this->lab, $x['order'], 2400);
        $this->asSystem(fn () => DB::table('invoices')->where('id', $invoice)->update(['status' => 'paid', 'amount_paid' => 2400]));
        $reports = $this->finalizeAll($x);

        $this->assertCount(3, $reports);
        $this->assertSame(1, $this->asSystem(fn () => DB::table('invoices')->where('order_id', $x['order']->id)->count()));
        $this->assertSame(1, $this->asSystem(fn () => DB::table('patient_portal_accounts')->where('patient_id', $x['order']->patient_id)->count()), 'one login for the patient, not one per report');
    }

    public function test_partial_approval_releases_only_the_approved_report_and_never_leaks_pending_values(): void
    {
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['chemistry' => 'pending']);
        $reports = $this->finalizeAll($x);

        $this->assertCount(2, $reports, 'the pending LFT has no report yet');
        $this->assertEqualsCanonicalizing(['MAIN-'.$x['order']->order_no.'-CBC', 'MAIN-'.$x['order']->order_no.'-USABD'], array_map(fn ($r) => $r->report_no, $reports));

        foreach ($reports as $r) {
            $this->assertNotNull($r->released_at);
            $this->assertStringNotContainsString('ALT (SGPT)', $this->pdfText($this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($r))));
        }

        $over = collect($this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->groupsOverview($x['order'])))->keyBy('label');
        $this->assertNull($over['Liver Function']['report_id']);
        $this->assertTrue($over['Liver Function']['pending']);
    }

    public function test_an_unpaid_invoice_holds_each_report_by_its_own_gate_in_per_test_mode(): void
    {
        $cat = $this->splitCatalog($this->lab);
        $this->asSystem(fn () => $this->ins('department_workflow_settings', ['company_id' => $this->lab['company']->id, 'department_id' => $cat['dept']['rad'], 'release_requires_payment' => false]));
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['chemistry' => 'pending']);
        $this->invoiceFor($this->lab, $x['order'], 2000);
        $reports = collect($this->finalizeAll($x))->keyBy('group_label');

        $this->assertCount(2, $reports);
        $this->assertNotNull($reports->first(fn ($r) => str_ends_with((string) $r->report_no, 'USABD'))->released_at);
        $this->assertNull($reports['Complete Blood Count']->released_at, 'CBC is held until paid, the ultrasound is not');
    }

    public function test_switching_to_combined_produces_one_report_and_the_invoice_stays_single(): void
    {
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['radiology' => null]);
        $first = $this->finalizeAll($x);
        $this->assertCount(2, $first);

        $this->setSplit($this->lab, 'combined');
        $second = $this->finalizeAll($x);
        $this->assertCount(1, $second);
        $this->assertSame('all', $second[0]->group_key);
        $this->assertCount(1, $this->finals($x['order']->id), 'the per-test reports were superseded');
        $this->assertSame(['superseded', 'superseded'], collect($first)->map(fn ($r) => $this->asSystem(fn () => Report::query()->withoutGlobalScopes()->find($r->id))->status)->all());
    }

    public function test_staff_payload_lists_every_report_with_status_signers_and_urls(): void
    {
        $x = $this->visit($this->lab, $this->patientFor($this->lab));
        $owner = $this->lab['owner'];
        $res = $this->as($owner)->postJson(route('reports.generate', ['order' => $x['order']->id]), [])->assertCreated();
        $this->assertCount(3, $res->json('reports'));
        $this->assertNotEmpty($res->json('reports.0.urls.download'));

        $groups = $this->as($owner)->getJson(route('reports.groups', ['order' => $x['order']->id]))->assertOk()->json('data');

        foreach ($groups as $g) {
            $this->assertSame('final', $g['status']);
            $this->assertNotEmpty($g['signers']);
            $this->assertArrayHasKey('view', $g['urls']);
            $this->assertArrayHasKey('print', $g['urls']);
        }

        $show = $this->as($owner)->getJson(route('reports.show', ['labReport' => $res->json('reports.0.id')]))->assertOk();
        $this->assertCount(3, $show->json('data.bundle'));
        $this->assertNotEmpty($show->json('data.bundle.0.signers'));
        $this->assertNotEmpty($show->json('data.bundle.0.urls.view'));
    }

    public function test_radiology_is_separate_by_default_even_when_the_lab_prints_combined(): void
    {
        $this->setSplit($this->lab, 'combined');
        $x = $this->visit($this->lab, $this->patientFor($this->lab));
        $reports = $this->finalizeAll($x);

        $this->assertEqualsCanonicalizing(['all', 'dept:'.$this->splitCatalog($this->lab)['dept']['rad']], array_map(fn ($r) => $r->group_key, $reports));
        $rad = collect($reports)->firstWhere('group_label', 'Radiology');
        $this->assertSame('MAIN-'.$x['order']->order_no.'-RAD', $rad->report_no);
        $this->assertStringContainsString('ULTRASOUND ABDOMEN', $this->pdfText($this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($rad))));
    }

    public function test_by_department_gives_every_report_its_own_number_link_signer_and_pdf(): void
    {
        $this->setSplit($this->lab, 'by_department');
        $radiologist = $this->staff($this->lab, 'Radiologist');
        $this->signatureProfile($this->lab, $this->lab['owner']);
        $this->asSystem(fn () => $this->ins('user_signatures', ['company_id' => $this->lab['company']->id, 'user_id' => $radiologist->id, 'display_name' => 'Dr. Rabia Radiologist', 'qualification' => 'FCPS (Radiology)', 'registration_body' => 'PMDC', 'registration_no' => '55555-R']));
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['radiologist' => $radiologist]);

        $reports = $this->finalizeAll($x);
        $this->assertCount(3, $reports);
        $this->assertCount(3, array_unique(array_map(fn ($r) => $r->report_no, $reports)));
        $this->assertCount(3, array_unique(array_map(fn ($r) => $r->verify_token_id, $reports)), 'each report has its own QR / verification link');

        $byLabel = collect($reports)->keyBy('group_label');
        $this->assertSame('MAIN-'.$x['order']->order_no.'-HEM', $byLabel['Hematology']->report_no);
        $this->assertSame('MAIN-'.$x['order']->order_no.'-CHEM', $byLabel['Chemistry']->report_no);

        $radPdf = $this->pdfText($this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($byLabel['Radiology'])));
        $hemPdf = $this->pdfText($this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($byLabel['Hematology'])));
        $this->assertStringContainsString('Dr. Rabia Radiologist', $radPdf);
        $this->assertStringNotContainsString('Dr. Farhan Ahmed', $radPdf, 'the radiology report is signed by the radiologist only');
        $this->assertStringContainsString('Dr. Farhan Ahmed', $hemPdf);
        $this->assertStringNotContainsString('Dr. Rabia', $hemPdf);
        $this->assertStringContainsString('Hemoglobin (Hb)', $hemPdf);
        $this->assertStringNotContainsString('ALT (SGPT)', $hemPdf, 'another department never prints on this report');
        $this->assertStringNotContainsString('ULTRASOUND', $hemPdf);

        $this->assertSame(1, $this->asSystem(fn () => DB::table('invoices')->where('order_id', $x['order']->id)->count()) + 1, 'splitting reports never touches billing (no invoice was created)');
    }

    public function test_per_test_prints_one_report_per_ordered_test(): void
    {
        $this->setSplit($this->lab, 'per_test');
        $x = $this->visit($this->lab, $this->patientFor($this->lab));
        $reports = $this->finalizeAll($x);

        $this->assertCount(3, $reports);
        $this->assertEqualsCanonicalizing(
            ['MAIN-'.$x['order']->order_no.'-CBC', 'MAIN-'.$x['order']->order_no.'-LFT', 'MAIN-'.$x['order']->order_no.'-USABD'],
            array_map(fn ($r) => $r->report_no, $reports),
        );
        $this->assertSame(['item:'.$x['items']['cbc']], collect($reports)->where('group_label', 'Complete Blood Count')->pluck('group_key')->all());
    }

    public function test_override_order_department_beats_branch_beats_company(): void
    {
        $east = $this->secondBranch($this->lab);
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['branch' => $east]);
        $grouper = app(ReportGrouper::class);
        $keys = fn () => $this->asSystem(fn () => array_map(fn ($g) => $g->key, $grouper->groupsFor($x['order']->refresh())));
        $cat = $this->splitCatalog($this->lab);

        $this->setSplit($this->lab, 'per_test');
        $this->assertCount(3, $keys());

        $this->setSplit($this->lab, 'combined', $east); // the branch beats the company
        $this->assertEqualsCanonicalizing(['all', 'dept:'.$cat['dept']['rad']], $keys());

        $this->setSplit($this->lab, 'by_department', null, $cat['dept']['chem']); // a company-wide department override
        $this->assertEqualsCanonicalizing(['all', 'dept:'.$cat['dept']['rad'], 'dept:'.$cat['dept']['chem']], $keys());

        $this->setSplit($this->lab, 'combined', $east, $cat['dept']['rad']); // a branch department override beats the built-in "imaging is separate"
        $this->assertEqualsCanonicalizing(['all', 'dept:'.$cat['dept']['chem']], $keys());

        $this->setSplit($this->lab, null, $east, $cat['dept']['rad']);
        $this->setSplit($this->lab, null, null, $cat['dept']['chem']);
        $this->setSplit($this->lab, null, $east);
        $this->assertCount(3, $keys(), 'removing the overrides falls back to the company default (per_test)');
    }

    public function test_each_group_has_its_own_version_chain_and_only_one_final(): void
    {
        $this->setSplit($this->lab, 'by_department');
        $x = $this->visit($this->lab, $this->patientFor($this->lab));
        $first = collect($this->finalizeAll($x))->keyBy('group_label');
        $radKey = $first['Radiology']->group_key;

        // amend ONLY the radiology report
        $again = $this->finalizeAll($x, null, ['groups' => [$radKey], 'amendment_reason' => 'Addendum: gallbladder re-checked']);
        $this->assertCount(1, $again);
        $this->assertSame(2, $again[0]->version);
        $this->assertSame('MAIN-'.$x['order']->order_no.'-RAD-R2', $again[0]->report_no);

        $finals = $this->finals($x['order']->id)->keyBy('group_label');
        $this->assertCount(3, $finals);
        $this->assertSame(1, $finals['Hematology']->version, 'the CBC report is untouched by a radiology amendment');
        $this->assertSame(2, $finals['Radiology']->version);
        $this->assertSame('superseded', $this->asSystem(fn () => Report::query()->withoutGlobalScopes()->find($first['Radiology']->id))->status);

        // the database refuses a second final in the same group
        $this->expectException(QueryException::class);
        $this->asSystem(fn () => DB::table('reports')->where('id', $first['Radiology']->id)->update(['status' => 'final']));
    }

    public function test_an_amendment_needs_a_reason_per_group(): void
    {
        $this->setSplit($this->lab, 'by_department');
        $x = $this->visit($this->lab, $this->patientFor($this->lab));
        $this->finalizeAll($x);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('An amendment needs a reason.');
        $this->finalizeAll($x, null, ['groups' => ['dept:'.$this->splitCatalog($this->lab)['dept']['hem']]]);
    }

    public function test_partial_release_per_group_and_only_changed_skips_up_to_date_reports(): void
    {
        $this->setSplit($this->lab, 'by_department');
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['radiology' => 'pending']);

        $reports = $this->finalizeAll($x);
        $this->assertCount(2, $reports, 'radiology has nothing approved yet: no radiology report, no error');
        $this->assertEqualsCanonicalizing(['Hematology', 'Chemistry'], array_map(fn ($r) => $r->group_label, $reports));
        $this->assertFalse((bool) $reports[0]->is_partial);

        // the radiologist approves later: only radiology is produced, the others stay v1
        $this->asSystem(function () use ($x) {
            $cat = $this->splitCatalog($this->lab);
            DB::table('order_items')->where('id', $x['items']['us'])->update(['status' => 'approved']);
            $this->ins('narrative_results', [
                'company_id' => $this->lab['company']->id, 'order_item_id' => $x['items']['us'], 'narrative_template_id' => $cat['template'], 'template_version' => 1, 'sections' => '[]',
                'impression' => 'Normal.', 'status' => 'approved', 'entered_by' => $this->lab['owner']->id, 'entered_at' => now(), 'verified_by' => $this->lab['owner']->id, 'verified_at' => now(),
                'approved_by' => $this->lab['owner']->id, 'approved_at' => now(),
            ]);
        });

        $second = $this->finalizeAll($x, null, ['only_changed' => true]);
        $this->assertCount(1, $second);
        $this->assertSame('Radiology', $second[0]->group_label);
        $this->assertSame(1, $second[0]->version);
        $this->assertCount(3, $this->finals($x['order']->id));
        $this->assertSame([1, 1, 1], $this->finals($x['order']->id)->pluck('version')->all());
    }

    public function test_a_partial_group_is_marked_partial_and_completes_as_version_two(): void
    {
        $this->setSplit($this->lab, 'by_department');
        // chemistry has an approved ALT plus a second test of the same department still pending
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['radiology' => null]);
        $this->asSystem(function () use ($x) {
            $cat = $this->splitCatalog($this->lab);
            $t2 = Test::factory()->state(['company_id' => $this->lab['company']->id, 'department_id' => $cat['dept']['chem']])->create(['name' => 'Urea', 'code' => 'UREA', 'sort_order' => 2]);
            $this->ins('order_items', ['company_id' => $this->lab['company']->id, 'order_id' => $x['order']->id, 'item_type' => 'test', 'test_id' => $t2->id, 'list_price' => 100, 'status' => 'in_progress']);
        });

        $reports = collect($this->finalizeAll($x))->keyBy('group_label');
        $this->assertTrue((bool) $reports['Chemistry']->is_partial, 'the chemistry report is preliminary');
        $this->assertFalse((bool) $reports['Hematology']->is_partial, 'the hematology report is complete and unaffected');
    }

    public function test_each_report_is_released_by_its_own_gate_while_one_invoice_stays_unpaid(): void
    {
        $this->setSplit($this->lab, 'by_department');
        $cat = $this->splitCatalog($this->lab);
        // radiology may go out before payment, hematology / chemistry may not (default)
        $this->asSystem(fn () => $this->ins('department_workflow_settings', ['company_id' => $this->lab['company']->id, 'department_id' => $cat['dept']['rad'], 'release_requires_payment' => false]));
        $x = $this->visit($this->lab, $this->patientFor($this->lab));
        $this->invoiceFor($this->lab, $x['order'], 2000);

        $reports = collect($this->finalizeAll($x))->keyBy('group_label');
        $this->assertNotNull($reports['Radiology']->released_at);
        $this->assertNull($reports['Hematology']->released_at);
        $this->assertNull($reports['Chemistry']->released_at);
        $this->assertSame(1, $this->asSystem(fn () => DB::table('invoices')->where('order_id', $x['order']->id)->count()), 'still ONE invoice');

        $this->expectException(ReportHeldException::class);
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->release($reports['Hematology']));
    }

    public function test_paying_releases_every_held_report_of_the_visit(): void
    {
        $this->setSplit($this->lab, 'by_department');
        $x = $this->visit($this->lab, $this->patientFor($this->lab));
        $invoice = $this->invoiceFor($this->lab, $x['order'], 2000);
        $this->finalizeAll($x);
        $this->assertSame(0, $this->finals($x['order']->id)->whereNotNull('released_at')->count());

        $this->asSystem(fn () => DB::table('invoices')->where('id', $invoice)->update(['status' => 'paid', 'amount_paid' => 2000]));
        $n = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->releaseIfPaid($x['order']));
        $this->assertSame(3, $n);
    }

    public function test_changing_the_split_mode_supersedes_the_old_combined_report(): void
    {
        $this->setSplit($this->lab, 'combined');
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['radiology' => null]);
        $old = $this->finalizeAll($x)[0];
        $this->assertSame('all', $old->group_key);

        $this->setSplit($this->lab, 'by_department');
        $new = $this->finalizeAll($x);
        $this->assertCount(2, $new);
        $this->assertSame('superseded', $this->asSystem(fn () => Report::query()->withoutGlobalScopes()->find($old->id))->status);
        $this->assertCount(2, $this->finals($x['order']->id));
    }

    public function test_the_bundle_link_lists_every_released_report_of_the_visit(): void
    {
        $this->setSplit($this->lab, 'by_department');
        $x = $this->visit($this->lab, $this->patientFor($this->lab));
        $reports = $this->finalizeAll($x);
        $url = $this->inLab($this->lab, fn () => app(VerificationLinks::class)->verificationUrl($reports[0]));

        $this->get($url)->assertOk()->assertDontSee('All reports of this visit');
        $this->post($url, ['dob' => '17-05-1990'])->assertRedirect();
        $page = $this->get($url)->assertOk()->assertSee('All reports of this visit');

        foreach ($reports as $r) {
            $page->assertSee($r->report_no);
        }

        $sibling = collect($reports)->firstWhere('id', '!=', $reports[0]->id);
        $pdf = $this->get($url.'/pdf/'.$sibling->id)->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        // a report of ANOTHER visit (or company) is never reachable through this link
        $other = $this->finalReport($this->lab);
        $this->get($url.'/pdf/'.$other['report']->id)->assertNotFound();
        $foreign = $this->createLab('Foreign Lab');
        $f = $this->finalReport($foreign);
        $this->get($url.'/pdf/'.$f['report']->id)->assertNotFound();
    }

    public function test_a_held_report_is_not_listed_in_the_bundle(): void
    {
        $this->setSplit($this->lab, 'by_department');
        $cat = $this->splitCatalog($this->lab);
        $this->asSystem(fn () => $this->ins('department_workflow_settings', ['company_id' => $this->lab['company']->id, 'department_id' => $cat['dept']['rad'], 'release_requires_payment' => false]));
        $x = $this->visit($this->lab, $this->patientFor($this->lab));
        $this->invoiceFor($this->lab, $x['order'], 2000);
        $reports = collect($this->finalizeAll($x))->keyBy('group_label');

        $url = $this->inLab($this->lab, fn () => app(VerificationLinks::class)->verificationUrl($reports['Radiology']));
        $this->post($url, ['dob' => '17-05-1990']);
        $this->get($url)->assertOk()->assertDontSee($reports['Hematology']->report_no);
        $this->get($url.'/pdf/'.$reports['Hematology']->id)->assertNotFound();
    }

    public function test_whatsapp_and_email_send_one_bundle_link(): void
    {
        Http::preventStrayRequests();
        $this->setSplit($this->lab, 'by_department');
        $x = $this->visit($this->lab, $this->patientFor($this->lab, ['phone' => '0300-1234567']));
        $this->finalizeAll($x);

        $out = $this->inLab($this->lab, fn () => app(ReportDeliveryService::class)->sendBundle($x['order'], 'whatsapp', null, ['via' => 'link'], $this->lab['owner']));
        $this->assertStringContainsString('your 3 reports are ready', urldecode((string) $out['wa_url']));
        $this->assertCount(3, $out['reports']);
        $this->assertSame(3, $this->asSystem(fn () => ReportDelivery::query()->withoutGlobalScopes()->whereIn('report_id', $out['reports'])->count()), 'every report records the delivery');
        $this->assertSame(1, $this->asSystem(fn () => DB::table('notification_logs')->where('company_id', $this->lab['company']->id)->count()), 'but only ONE message went out');
    }

    public function test_staff_endpoints_groups_generate_preview_settings(): void
    {
        $x = $this->visit($this->lab, $this->patientFor($this->lab));
        $owner = $this->lab['owner'];

        $this->as($owner)->putJson(route('reports.split.update'), ['mode' => 'by_department'])->assertOk()->assertJsonPath('data.company_default', 'by_department');
        $this->as($owner)->putJson(route('reports.split.update'), ['mode' => 'nonsense'])->assertStatus(422);

        $groups = $this->as($owner)->getJson(route('reports.groups', ['order' => $x['order']->id]))->assertOk()->json('data');
        $this->assertCount(3, $groups);
        $this->assertTrue($groups[0]['has_approved']);

        $res = $this->as($owner)->postJson(route('reports.generate', ['order' => $x['order']->id]), [])->assertCreated();
        $this->assertCount(3, $res->json('reports'));
        $this->assertSame($res->json('reports.0.id'), $res->json('data.id'));

        $list = $this->as($owner)->getJson(route('reports.index', ['filter' => ['group_key' => $groups[2]['key']]]))->assertOk();
        $this->assertCount(1, $list->json('data'));

        $show = $this->as($owner)->getJson(route('reports.show', ['labReport' => $res->json('reports.0.id')]))->assertOk();
        $this->assertCount(3, $show->json('data.bundle'));
        $this->assertCount(1, $show->json('data.versions'));

        $this->as($owner)->get(route('reports.preview', ['order' => $x['order']->id, 'group' => $groups[1]['key']]))->assertOk();
        $this->as($owner)->get(route('reports.preview', ['order' => $x['order']->id, 'group' => 'dept:'.Str::uuid()]))->assertNotFound();
    }

    public function test_cross_company_isolation_for_groups_settings_and_reports(): void
    {
        $this->setSplit($this->lab, 'by_department');
        $x = $this->visit($this->lab, $this->patientFor($this->lab));
        $reports = $this->finalizeAll($x);

        $other = $this->createLab('Other Lab');
        $stranger = $other['owner'];

        $this->as($stranger)->getJson(route('reports.groups', ['order' => $x['order']->id]))->assertNotFound();
        $this->as($stranger)->postJson(route('reports.generate', ['order' => $x['order']->id]), [])->assertNotFound();
        $this->as($stranger)->getJson(route('reports.show', ['labReport' => $reports[0]->id]))->assertNotFound();
        $this->as($stranger)->get(route('reports.pdf', ['labReport' => $reports[0]->id]))->assertNotFound();
        $this->assertCount(0, $this->as($stranger)->getJson(route('reports.index'))->json('data'));

        // the other company's split setting never leaks in either direction
        $this->as($stranger)->putJson(route('reports.split.update'), ['mode' => 'per_test'])->assertOk();
        $this->assertSame('by_department', $this->asSystem(fn () => app(ReportGrouper::class)->settings($this->lab['company']->id, null)[0]));
        $this->assertSame('per_test', $this->asSystem(fn () => app(ReportGrouper::class)->settings($other['company']->id, null)[0]));
        $this->as($stranger)->putJson(route('reports.split.update'), ['mode' => 'combined', 'department_id' => $this->splitCatalog($this->lab)['dept']['hem']])->assertStatus(422);
    }

    public function test_rejects_a_report_group_key_that_is_not_well_formed(): void
    {
        $x = $this->visit($this->lab, $this->patientFor($this->lab));
        $this->as($this->lab['owner'])->postJson(route('reports.generate', ['order' => $x['order']->id]), ['groups' => ["all'; drop table reports;--"]])->assertStatus(422);
    }
}
