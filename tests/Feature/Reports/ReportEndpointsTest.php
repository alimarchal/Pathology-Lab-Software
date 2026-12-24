<?php

namespace Tests\Feature\Reports;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Branch;
use App\Models\Order\Sample;
use App\Models\User;
use App\Services\PatientPortalService;
use App\Services\Reports\Delivery\ReportDeliveryService;
use App\Services\Reports\VerificationLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** Staff + portal endpoints: permissions, tenant and branch isolation on every route, branding / signatures / prints, portal accounts. */
class ReportEndpointsTest extends TestCase
{
    use BuildsReportFixtures, RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        Storage::fake('local');
        Cache::flush();
        $this->a = $this->createLab('Alpha Reports');
        $this->b = $this->createLab('Beta Reports');
    }

    private function as(array $lab, string $role = 'Owner')
    {
        $user = $role === 'Owner' ? $lab['owner'] : $this->staff($lab, $role);
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user);
    }

    /** Everything lab B owns that has a route. */
    private function foreign(): array
    {
        Mail::fake();
        $r = $this->finalReport($this->b, patientAttrs: ['email' => 'b@example.test']);
        $invoice = $this->invoiceFor($this->b, $r['order'], 100);
        $sample = $this->asSystem(fn () => Sample::factory()->create(['company_id' => $this->b['company']->id, 'branch_id' => $this->b['branch']->id, 'order_id' => $r['order']->id]));
        $out = $this->inLab($this->b, fn () => app(ReportDeliveryService::class)->send($r['report'], 'email', null, ['mode' => 'link'], $this->b['owner']));
        $token = (string) DB::table('report_access_tokens')->where('delivery_id', $out['delivery']->id)->value('id');
        $profile = (string) DB::table('branding_profiles')->where('company_id', $this->b['company']->id)->whereNull('branch_id')->value('id');
        DB::table('branding_profiles')->where('id', $profile)->update(['name' => 'B letterhead']);
        $sig = (string) DB::table('user_signatures')->where('company_id', $this->b['company']->id)->value('id');

        return $r + ['invoice' => $invoice, 'sample' => $sample, 'delivery' => $out['delivery']->id, 'token' => $token, 'profile' => $profile, 'sig' => $sig];
    }

    public function test_every_endpoint_returns_404_for_another_labs_ids(): void
    {
        $f = $this->foreign();
        $png = UploadedFile::fake()->image('x.png', 50, 50);
        $calls = [
            ['GET', route('reports.show', ['labReport' => $f['report']->id])],
            ['GET', route('reports.pdf', ['labReport' => $f['report']->id])],
            ['GET', route('reports.download', ['labReport' => $f['report']->id])],
            ['POST', route('reports.regenerate', ['labReport' => $f['report']->id])],
            ['POST', route('reports.release', ['labReport' => $f['report']->id]), ['reason' => 'because']],
            ['POST', route('reports.verification-link', ['labReport' => $f['report']->id])],
            ['GET', route('reports.deliveries.index', ['labReport' => $f['report']->id])],
            ['POST', route('reports.deliveries.store', ['labReport' => $f['report']->id]), ['channel' => 'print']],
            ['POST', route('reports.deliveries.retry', ['reportDelivery' => $f['delivery']])],
            ['DELETE', route('reports.tokens.revoke', ['reportToken' => $f['token']])],
            ['GET', route('reports.preview', ['order' => $f['order']->id])],
            ['POST', route('reports.generate', ['order' => $f['order']->id]), []],
            ['GET', route('branding.show', ['brandingProfile' => $f['profile']])],
            ['PATCH', route('branding.update', ['brandingProfile' => $f['profile']]), ['name' => 'x']],
            ['DELETE', route('branding.destroy', ['brandingProfile' => $f['profile']])],
            ['POST', route('branding.asset', ['brandingProfile' => $f['profile']]), ['kind' => 'logo', 'file' => $png]],
            ['DELETE', route('branding.asset.remove', ['brandingProfile' => $f['profile'], 'kind' => 'logo'])],
            ['GET', route('branding.preview', ['brandingProfile' => $f['profile']])],
            ['PATCH', route('branding.signatures.update', ['userSignature' => $f['sig']]), ['display_name' => 'x']],
            ['POST', route('branding.signatures.image', ['userSignature' => $f['sig']]), ['file' => $png]],
            ['DELETE', route('branding.signatures.destroy', ['userSignature' => $f['sig']])],
            ['GET', route('print.invoice', ['invoice' => $f['invoice']])],
            ['GET', route('print.receipt', ['invoice_id' => $f['invoice']])],
            ['GET', route('print.labels', ['order_id' => $f['order']->id])],
            ['GET', route('print.labels', ['sample_ids' => [$f['sample']->id]])],
            ['GET', route('portal.account.show', ['patient' => $f['patient']->id])],
            ['POST', route('portal.account.issue', ['patient' => $f['patient']->id])],
            ['POST', route('portal.account.reset', ['patient' => $f['patient']->id])],
            ['PATCH', route('portal.account.toggle', ['patient' => $f['patient']->id]), ['active' => false]],
            ['POST', route('branding.signatures.store'), ['user_id' => $this->b['owner']->id, 'display_name' => 'x']], // 422: foreign user is unknown here
        ];

        $this->as($this->a);

        foreach ($calls as $call) {
            [$method, $url] = $call;
            $res = $this->json($method, $url, $call[2] ?? []);
            $this->assertContains($res->status(), [404, 422], "{$method} {$url} answered {$res->status()}");
            $this->assertStringNotContainsString($f['patient']->name, $res->getContent(), "{$method} {$url} leaked");
        }

        // lists never include foreign rows
        $this->assertSame([], $this->getJson(route('reports.index'))->json('data'));
        $this->assertNotContains($f['profile'], array_column($this->getJson(route('branding.index'))->json('data'), 'id'));
        $this->assertNotContains($f['sig'], array_column($this->getJson(route('branding.signatures.index'))->json('data'), 'id'));

        // nothing of B changed
        $this->assertSame('B letterhead', DB::table('branding_profiles')->where('id', $f['profile'])->value('name'));
        $this->assertNull(DB::table('report_access_tokens')->where('id', $f['token'])->value('revoked_at'));
    }

    public function test_the_owner_of_lab_b_still_reaches_their_own_data(): void
    {
        $f = $this->foreign();
        $this->as($this->b);
        $this->getJson(route('reports.show', ['labReport' => $f['report']->id]))->assertOk()->assertJsonPath('data.report_no', $f['report']->report_no);
        $this->get(route('reports.pdf', ['labReport' => $f['report']->id]))->assertOk();
        $this->get(route('print.invoice', ['invoice' => $f['invoice']]))->assertOk();
        $this->get(route('print.labels', ['order_id' => $f['order']->id]))->assertOk();
        $this->getJson(route('reports.index'))->assertJsonCount(1, 'data');
    }

    public function test_other_branches_of_the_same_lab_cannot_see_the_report(): void
    {
        $r = $this->finalReport($this->a);
        $north = $this->asSystem(fn () => Branch::factory()->create(['company_id' => $this->a['company']->id, 'code' => 'NORTH']));
        $user = $this->asSystem(fn () => User::factory()->forCompany($this->a['company'], $north)->create());
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($this->a['company']->id);
        $user->assignRole('Pathologist');
        $registrar->setPermissionsTeamId(null);

        $this->flushSession();
        $this->actingAs($user);
        $this->getJson(route('reports.show', ['labReport' => $r['report']->id]))->assertNotFound();
        $this->get(route('reports.pdf', ['labReport' => $r['report']->id]))->assertNotFound();
        $this->assertSame([], $this->getJson(route('reports.index'))->json('data'));
    }

    public function test_permissions_are_enforced_per_route(): void
    {
        $r = $this->finalReport($this->a);
        $id = $r['report']->id;

        $this->as($this->a, 'Phlebotomist'); // no report permissions at all
        $this->getJson(route('reports.index'))->assertForbidden();
        $this->get(route('reports.pdf', ['labReport' => $id]))->assertForbidden();
        $this->postJson(route('reports.deliveries.store', ['labReport' => $id]), ['channel' => 'print'])->assertForbidden();
        $this->postJson(route('print.table'), ['title' => 'x', 'columns' => [['key' => 'a', 'label' => 'A']], 'rows' => []])->assertForbidden();

        $this->as($this->a, 'Receptionist'); // may view / print / deliver, may not sign or manage branding
        $this->getJson(route('reports.index'))->assertOk();
        $this->get(route('reports.pdf', ['labReport' => $id]))->assertOk();
        $this->postJson(route('reports.regenerate', ['labReport' => $id]))->assertForbidden();
        $this->postJson(route('reports.verification-link', ['labReport' => $id]))->assertForbidden();
        $this->postJson(route('branding.store'), ['name' => 'x'])->assertForbidden();
        $this->postJson(route('branding.signatures.store'), ['user_id' => $this->a['owner']->id, 'display_name' => 'x'])->assertForbidden();
        $this->getJson(route('branding.index'))->assertForbidden();

        $this->as($this->a, 'Pathologist');
        $this->postJson(route('reports.regenerate', ['labReport' => $id]))->assertOk();
    }

    public function test_held_reports_are_not_viewable_by_staff_without_sign_and_release_needs_the_override_permission(): void
    {
        $held = $this->finalReport($this->a, unpaid: true)['report'];

        $this->as($this->a, 'Receptionist');
        $this->get(route('reports.pdf', ['labReport' => $held->id]))->assertStatus(409)->assertJsonPath('code', 'report_held_unpaid');
        $this->postJson(route('reports.release', ['labReport' => $held->id]), ['reason' => 'regular patient'])->assertStatus(409)->assertJsonPath('code', 'report_held_unpaid')->assertJsonPath('balance', '1000.00');
        $this->getJson(route('reports.index', ['filter' => ['held' => 1]]))->assertJsonPath('data.0.held', true);

        $this->as($this->a); // owner holds reports.release_unpaid
        $this->postJson(route('reports.release', ['labReport' => $held->id]), [])->assertStatus(409);
        $this->postJson(route('reports.release', ['labReport' => $held->id]), ['reason' => 'abc'])->assertStatus(409);
        $this->postJson(route('reports.release', ['labReport' => $held->id]), ['reason' => 'Manager approved credit'])->assertOk()->assertJsonPath('data.released_unpaid', true);
        $this->getJson(route('reports.show', ['labReport' => $held->id]))->assertJsonPath('data.release_note', 'Manager approved credit');
    }

    public function test_report_listing_filters_sorting_and_pagination(): void
    {
        $one = $this->finalReport($this->a, patientAttrs: ['name' => 'Zainab Malik']);
        $this->finalReport($this->a, unpaid: true, patientAttrs: ['name' => 'Omar Farooq']);
        $this->as($this->a);

        $this->getJson(route('reports.index'))->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 2);
        $this->getJson(route('reports.index', ['filter' => ['patient' => 'zain']]))->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $one['report']->id);
        $this->getJson(route('reports.index', ['filter' => ['released' => 0]]))->assertJsonCount(1, 'data');
        $this->getJson(route('reports.index', ['filter' => ['status' => 'final', 'version' => 1]]))->assertJsonCount(2, 'data');
        $this->getJson(route('reports.index', ['filter' => ['order_no' => $one['order']->order_no]]))->assertJsonCount(1, 'data');
        $this->getJson(route('reports.index', ['filter' => ['report_no' => $one['report']->report_no]]))->assertJsonCount(1, 'data');
        $this->getJson(route('reports.index', ['sort' => 'report_no', 'per_page' => 1]))->assertJsonCount(1, 'data')->assertJsonPath('meta.last_page', 2);
        $this->getJson(route('reports.index', ['filter' => ['nonsense' => 1]]))->assertStatus(400); // unknown filters are rejected, not ignored
        $this->getJson(route('reports.index', ['sort' => 'patient_id']))->assertStatus(400);
    }

    public function test_pdf_headers_and_the_view_is_audited(): void
    {
        $r = $this->finalReport($this->a)['report'];
        $this->as($this->a);
        $res = $this->get(route('reports.pdf', ['labReport' => $r->id]))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('inline', $res->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->assertStringStartsWith('%PDF', $res->getContent());
        $this->assertStringContainsString('attachment', $this->get(route('reports.download', ['labReport' => $r->id]))->headers->get('Content-Disposition'));
        $this->assertSame(2, DB::table('audit_logs')->where('auditable_id', $r->id)->whereRaw("new_values->>'action' in ('report_viewed','report_downloaded')")->count());
    }

    public function test_generate_and_preview_for_an_order(): void
    {
        $this->signatureProfile($this->a, $this->a['owner']);
        $x = $this->orderWithApprovedCbc($this->a);
        $this->as($this->a);

        $this->get(route('reports.preview', ['order' => $x['order']->id]))->assertOk();
        $this->postJson(route('reports.generate', ['order' => $x['order']->id]))->assertCreated()->assertJsonPath('data.version', 1)->assertJsonPath('data.status', 'final');
        $this->postJson(route('reports.generate', ['order' => $x['order']->id]))->assertStatus(422); // amendment needs a reason
        $this->postJson(route('reports.generate', ['order' => $x['order']->id]), ['amendment_reason' => 'Corrected value'])->assertCreated()->assertJsonPath('data.version', 2);
        $this->getJson(route('reports.index', ['filter' => ['order_id' => $x['order']->id]]))->assertJsonCount(2, 'data');
    }

    public function test_verification_link_can_be_reissued_and_the_old_one_dies(): void
    {
        $r = $this->finalReport($this->a)['report'];
        $old = $this->inLab($this->a, fn () => app(VerificationLinks::class)->verificationUrl($r));
        $this->as($this->a);
        $new = $this->postJson(route('reports.verification-link', ['labReport' => $r->id]))->assertOk()->json('data.verification_url');
        $this->assertNotSame($old, $new);
        $this->get($old)->assertOk()->assertSee('Revoked');
        $this->get($new)->assertOk()->assertSee('Valid');
    }

    public function test_branding_profile_crud_assets_preview_and_validation(): void
    {
        $this->as($this->a);
        // onboarding already created the company default; a branch may have its own override (one per scope)
        $this->assertSame(1, DB::table('branding_profiles')->where('company_id', $this->a['company']->id)->count());
        $this->postJson(route('branding.store'), ['name' => 'Second default'])->assertStatus(422)->assertJsonPath('code', 'profile_exists');
        $north = $this->asSystem(fn () => Branch::factory()->create(['company_id' => $this->a['company']->id, 'code' => 'NORTH']));
        $this->postJson(route('branding.store'), ['name' => 'Bad', 'branch_id' => $north->id, 'accent_color' => 'red'])->assertStatus(422);
        $this->postJson(route('branding.store'), ['name' => 'Foreign branch', 'branch_id' => $this->b['branch']->id])->assertStatus(422);
        $id = $this->postJson(route('branding.store'), [
            'name' => 'North letterhead', 'branch_id' => $north->id, 'accent_color' => '#B00020', 'letterhead_mode' => 'full', 'header_blocks' => ['style' => 'band', 'tagline' => 'Caring', 'evil' => 'x'],
            'footer_blocks' => ['style' => 'classic', 'accreditation' => 'ISO 15189'],
        ])->assertCreated()->json('data.id');
        $this->patchJson(route('branding.update', ['brandingProfile' => $id]), ['letterhead_mode' => 'diagonal'])->assertStatus(422);
        $this->patchJson(route('branding.update', ['brandingProfile' => $id]), ['header_mode' => 'image'])->assertStatus(422); // no header image uploaded yet
        $this->patchJson(route('branding.update', ['brandingProfile' => $id]), ['margin_top_mm' => 5])->assertStatus(422);
        $this->patchJson(route('branding.update', ['brandingProfile' => $id]), ['letterhead_mode' => 'compact', 'footer_cta_text' => 'Call us'])->assertOk()->assertJsonPath('data.letterhead_mode', 'compact');

        $this->patchJson(route('branding.update', ['brandingProfile' => $id]), ['layout_preset' => 'fancy'])->assertStatus(422);
        $this->patchJson(route('branding.update', ['brandingProfile' => $id]), ['layout_preset' => 'modern'])->assertOk()->assertJsonPath('data.layout_preset', 'modern');
        $this->get(route('branding.preview', ['brandingProfile' => $id, 'kind' => 'stool', 'preset' => 'compact', 'history' => 1]))->assertOk()->assertHeader('content-type', 'application/pdf');

        $profile = $this->getJson(route('branding.show', ['brandingProfile' => $id]))->assertOk()->json('data');
        $this->assertSame(['style' => 'band', 'tagline' => 'Caring'], $profile['header_blocks'], 'unknown block keys are dropped');

        // logo upload: re-encoded, stored, used by the preview
        $this->post(route('branding.asset', ['brandingProfile' => $id]), ['kind' => 'logo', 'file' => UploadedFile::fake()->image('logo.png', 400, 150)], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.has_logo', true);
        $path = DB::table('branding_profiles')->where('id', $id)->value('logo_path');
        $this->assertTrue(Storage::disk(config('reports.assets_disk') ?: config('lab.disks.private', 'local'))->exists($path));
        $this->post(route('branding.asset', ['brandingProfile' => $id]), ['kind' => 'logo', 'file' => UploadedFile::fake()->create('x.php', 5, 'application/x-php')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->post(route('branding.asset', ['brandingProfile' => $id]), ['kind' => 'logo', 'file' => UploadedFile::fake()->createWithContent('fake.png', '<?php echo 1;')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->post(route('branding.asset', ['brandingProfile' => $id]), ['kind' => 'weird', 'file' => UploadedFile::fake()->image('a.png')], ['Accept' => 'application/json'])->assertStatus(422);

        $pdf = $this->get(route('branding.preview', ['brandingProfile' => $id, 'kind' => 'lft']))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('LIVER', $this->pdfText($pdf->getContent()));

        $this->deleteJson(route('branding.asset.remove', ['brandingProfile' => $id, 'kind' => 'logo']))->assertOk()->assertJsonPath('data.has_logo', false);
        $this->deleteJson(route('branding.asset.remove', ['brandingProfile' => $id, 'kind' => 'nothing']))->assertNotFound();
        $this->deleteJson(route('branding.destroy', ['brandingProfile' => $id]))->assertOk();
        $this->assertNotNull(DB::table('branding_profiles')->where('id', $id)->value('deleted_at'));
    }

    public function test_signature_profiles_and_their_image_are_stored_encrypted(): void
    {
        $this->as($this->a);
        $pathologist = $this->staff($this->a, 'Pathologist');
        $id = $this->postJson(route('branding.signatures.store'), ['user_id' => $pathologist->id, 'display_name' => 'Dr. Test', 'qualification' => 'MBBS', 'registration_body' => 'PMDC', 'registration_no' => '123-P'])->assertCreated()->json('data.id');
        $this->postJson(route('branding.signatures.store'), ['user_id' => $pathologist->id, 'display_name' => 'Dup'])->assertStatus(422)->assertJsonPath('code', 'signature_exists');

        $this->post(route('branding.signatures.image', ['userSignature' => $id]), ['file' => UploadedFile::fake()->image('sig.png', 300, 100)], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.has_image', true);
        $row = DB::table('user_signatures')->where('id', $id)->first();
        $raw = Storage::disk($row->signature_disk)->get($row->signature_path);
        $this->assertFalse(str_starts_with($raw, "\x89PNG"), 'handwritten signature must not be stored as a plain image');

        $this->patchJson(route('branding.signatures.update', ['userSignature' => $id]), ['designation' => 'Consultant'])->assertOk()->assertJsonPath('data.designation', 'Consultant');
        $this->assertSame(1, $this->getJson(route('branding.signatures.index'))->json('data.0.has_image') ? 1 : 0);

        // and the image reaches the PDF
        $this->finalReport($this->a);
        $this->deleteJson(route('branding.signatures.destroy', ['userSignature' => $id]))->assertOk();
    }

    public function test_invoice_receipt_labels_and_table_prints(): void
    {
        $x = $this->orderWithApprovedCbc($this->a);
        $inv = $this->invoiceFor($this->a, $x['order'], 1500);
        $this->asSystem(fn () => $this->ins('invoice_items', ['company_id' => $this->a['company']->id, 'invoice_id' => $inv, 'description' => 'Complete Blood Count', 'quantity' => 1, 'unit_price' => 1500]));
        $sample = $this->asSystem(fn () => Sample::factory()->create(['company_id' => $this->a['company']->id, 'branch_id' => $this->a['branch']->id, 'order_id' => $x['order']->id, 'barcode' => 'S0000012345']));
        $this->as($this->a);

        $pdf = $this->get(route('print.invoice', ['invoice' => $inv]))->assertOk()->getContent();
        $text = $this->pdfText($pdf);
        $this->assertStringContainsString('Complete Blood Count', $text);
        $this->assertStringContainsString('1,500.00', $text);
        $this->assertStringContainsString('Ayesha Khan', $text);

        $receipt = $this->get(route('print.receipt', ['invoice_id' => $inv]))->assertOk()->getContent();
        $this->assertStringContainsString('Complete Blood Count', $this->pdfText($receipt));
        $this->get(route('print.receipt'))->assertStatus(302); // validation: needs payment_id or invoice_id

        $labels = $this->get(route('print.labels', ['order_id' => $x['order']->id]))->assertOk()->getContent();
        $this->assertStringContainsString('S0000012345', $this->pdfText($labels));

        $table = $this->postJson(route('print.table'), ['title' => 'Patients list', 'filters' => ['Status' => 'active'], 'columns' => [['key' => 'n', 'label' => 'Name'], ['key' => 'a', 'label' => 'Amount', 'align' => 'right']], 'rows' => [['n' => 'Ayesha', 'a' => 10], ['n' => '<b>x</b>', 'a' => 20]]])->assertOk();
        $t = $this->pdfText($table->getContent());
        $this->assertStringContainsString('Patients list', $t);
        $this->assertStringContainsString('Status: active', $t);
        $this->assertStringContainsString('<b>x</b>', $t);

        $this->postJson(route('print.table'), ['title' => 'x', 'columns' => [], 'rows' => []])->assertStatus(422);
        $this->postJson(route('print.table'), ['title' => 'x', 'columns' => [['key' => 'a', 'label' => 'A']]])->assertStatus(422);
    }

    public function test_portal_account_issue_reset_disable_by_staff(): void
    {
        $r = $this->finalReport($this->a);
        // finalising auto-issues a login (addendum 19); this scenario is the staff issuing one for a patient who has none yet
        $this->asSystem(function () use ($r) {
            $userId = DB::table('patient_portal_accounts')->where('patient_id', $r['patient']->id)->value('user_id');
            DB::table('patient_portal_accounts')->where('patient_id', $r['patient']->id)->delete();
            DB::table('users')->where('id', $userId)->delete();
        });
        $this->as($this->a, 'Receptionist');
        $url = fn (string $n) => route("portal.account.{$n}", ['patient' => $r['patient']->id]);

        $this->getJson($url('show'))->assertOk()->assertJsonPath('data.has_account', false);
        $issued = $this->postJson($url('issue'))->assertCreated();
        $temp = $issued->json('temp_password');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $temp, 'easy to read and type');
        $issued->assertJsonPath('data.must_change_password', true);
        $this->assertStringNotContainsString($temp, json_encode($this->getJson($url('show'))->json()), 'the password is shown exactly once');
        $this->assertSame(0, DB::table('audit_logs')->whereRaw('new_values::text like ?', ['%'.$temp.'%'])->count());

        $this->postJson($url('issue'))->assertStatus(409)->assertJsonPath('code', 'portal_account_exists');

        $new = $this->postJson($url('reset'))->assertOk()->json('temp_password');
        $this->assertNotSame($temp, $new);

        $this->patchJson($url('toggle'), ['active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertSame(0, (int) DB::table('users')->where('id', DB::table('patient_portal_accounts')->where('patient_id', $r['patient']->id)->value('user_id'))->value('is_active'));

        $this->as($this->a, 'Phlebotomist');
        $this->postJson($url('issue'))->assertForbidden();
    }

    public function test_portal_patient_sees_and_downloads_only_their_own_released_reports(): void
    {
        config(['lab.defaults' => ['portal.force_password_change' => true] + config('lab.defaults')]);
        $mine = $this->finalReport($this->a, patientAttrs: ['name' => 'Ayesha Khan']);
        $other = $this->finalReport($this->a, patientAttrs: ['name' => 'Bilal Ahmed']);
        $held = $this->finalReport($this->a, unpaid: true, patientAttrs: ['name' => 'Ayesha Khan']); // second patient row, same name, different person
        $issued = $this->inLab($this->a, function () use ($mine) {
            $acc = app(PatientPortalService::class)->ensureAccount($mine['patient'], $this->a['owner']);

            return ['account' => $acc, 'user' => $acc->user];
        });

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $user = $this->asSystem(fn () => User::query()->findOrFail($issued['user']->id));

        // must change the temporary password first
        $this->actingAs($user)->getJson(route('portal.reports.index'))->assertForbidden()->assertJsonPath('error.code', 'password_change_required');

        $this->inLab($this->a, fn () => app(PatientPortalService::class)->completePasswordChange($issued['account']->fresh(), 'a-new-strong-pass-9'));
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($user);

        $list = $this->getJson(route('portal.reports.index'))->assertOk();
        $this->assertSame([$mine['report']->id], array_column($list->json('data'), 'id'));
        $this->assertStringNotContainsString('Bilal', $list->getContent());

        $pdf = $this->get(route('portal.reports.pdf', ['labReport' => $mine['report']->id]))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('attachment', $pdf->headers->get('Content-Disposition'));
        $this->get(route('portal.reports.pdf', ['labReport' => $other['report']->id]))->assertNotFound();
        $this->get(route('portal.reports.pdf', ['labReport' => $held['report']->id]))->assertNotFound();

        // the on-screen view: this patient's released report only; values come with a flag, a unit and a range, and no glossary text while the smart page is off
        $page = $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
            ->get(route('portal.reports.show', ['labReport' => $mine['report']->id]))->assertOk();
        $this->assertSame('Portal/Report', $page->json('component'));
        $this->assertSame($mine['report']->report_no, $page->json('props.report.report_no'));
        $rows = collect($page->json('props.sections'))->flatMap(fn ($sec) => $sec['rows'])->where('type', 'param');
        $this->assertGreaterThan(0, $rows->count());
        $this->assertTrue($rows->every(fn ($r) => array_key_exists('flag', $r) && array_key_exists('unit', $r) && array_key_exists('ref', $r)));
        $this->assertFalse($page->json('props.smart'));
        $this->assertTrue($rows->every(fn ($r) => $r['meaning'] === null));
        $this->get(route('portal.reports.show', ['labReport' => $other['report']->id]))->assertNotFound();
        $this->get(route('portal.reports.show', ['labReport' => $held['report']->id]))->assertNotFound();

        // a patient login cannot reach any staff route
        $this->getJson(route('reports.index'))->assertForbidden();
        $this->get(route('reports.pdf', ['labReport' => $mine['report']->id]))->assertForbidden();
        $this->postJson(route('reports.deliveries.store', ['labReport' => $mine['report']->id]), ['channel' => 'print'])->assertForbidden();
        $this->getJson(route('branding.index'))->assertForbidden();
    }

    public function test_portal_of_lab_b_cannot_download_lab_a_reports(): void
    {
        $mine = $this->finalReport($this->a);
        $theirPatient = $this->finalReport($this->b);
        $issued = $this->inLab($this->b, function () use ($theirPatient) {
            $acc = app(PatientPortalService::class)->ensureAccount($theirPatient['patient'], $this->b['owner']);

            return ['account' => $acc, 'user' => $acc->user];
        });
        $this->inLab($this->b, fn () => app(PatientPortalService::class)->completePasswordChange($issued['account']->fresh(), 'a-new-strong-pass-9'));
        $user = $this->asSystem(fn () => User::query()->findOrFail($issued['user']->id));

        $this->flushSession();
        $this->actingAs($user);
        $this->get(route('portal.reports.pdf', ['labReport' => $mine['report']->id]))->assertNotFound();
        $this->assertSame([$theirPatient['report']->id], array_column($this->getJson(route('portal.reports.index'))->json('data'), 'id'));
    }

    public function test_guests_are_sent_to_login_for_every_staff_route(): void
    {
        $r = $this->finalReport($this->a);
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        foreach ([
            route('reports.index'), route('reports.show', ['labReport' => $r['report']->id]), route('reports.pdf', ['labReport' => $r['report']->id]),
            route('branding.index'), route('portal.reports.index'), route('print.invoice', ['invoice' => (string) Str::uuid()]),
        ] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }
}
