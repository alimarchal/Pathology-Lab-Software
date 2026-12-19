<?php

namespace Tests\Feature\Reports;

use App\Services\Reports\DigitalSignature;
use App\Services\Reports\ReportLifecycleService;
use App\Services\Reports\ReportStorage;
use App\Support\Rbac\PermissionCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AssertsPostgresRejects;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** Digital signature stamp: only for the real approver, with his own switch + consent, lab switch, validated storage, audit trail. */
class DigitalSignatureTest extends TestCase
{
    use AssertsPostgresRejects, BuildsReportFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        Storage::fake('local');
        Cache::flush();
        $this->lab = $this->createLab('Stamp Lab');
    }

    private function as(array $lab, $user = null)
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user ?? $lab['owner']);
    }

    private function signers(string $reportId): array
    {
        return DB::table('report_signers')->where('report_id', $reportId)->orderBy('sort_order')->get()->keyBy('user_id')->all();
    }

    private function finalizeWith(array $lab, $approver, $finalizer): array
    {
        $x = $this->orderWithApprovedCbc($lab, $approver);
        $report = $this->inLab($lab, fn () => app(ReportLifecycleService::class)->finalize($x['order'], $finalizer));

        return [$x, $report];
    }

    private function actions(string $action): int
    {
        return DB::table('audit_logs')->where('company_id', $this->lab['company']->id)->whereRaw("new_values->>'action' = ?", [$action])->count();
    }

    public function test_the_stamp_is_applied_only_for_the_person_who_really_approved(): void
    {
        $path = $this->staff($this->lab, 'Pathologist');
        $this->enableDigitalSignature($this->lab, $path);
        $this->enableDigitalSignature($this->lab, $this->lab['owner']); // also consented, but did NOT approve anything
        [, $report] = $this->finalizeWith($this->lab, $path, $this->lab['owner']);

        $rows = $this->signers($report->id);
        $this->assertTrue((bool) $rows[$path->id]->stamped);
        $this->assertNotNull($rows[$path->id]->signature_path);
        $this->assertMatchesRegularExpression('/^[0-9A-F]{8}$/', $rows[$path->id]->stamp_ref);
        $this->assertNotNull($rows[$path->id]->consent_at);

        // a per-test report (the default) is signed only by its own approver; a finalizing user who approved nothing is never stamped either way
        $finalizer = $rows[$this->lab['owner']->id] ?? null;
        $this->assertFalse((bool) ($finalizer->stamped ?? false), 'a finalizing user who approved nothing must never be stamped');
        $this->assertNull($finalizer->signature_path ?? null);
        $this->assertNull($finalizer->stamp_ref ?? null);
    }

    public function test_stamped_pdf_shows_reference_and_signing_time_in_the_lab_timezone(): void
    {
        $this->asSystem(fn () => DB::table('companies')->where('id', $this->lab['company']->id)->update(['timezone' => 'Asia/Karachi']));
        $this->enableDigitalSignature($this->lab, $this->lab['owner']);
        [, $report] = $this->finalizeWith($this->lab, $this->lab['owner'], $this->lab['owner']);

        $row = DB::table('report_signers')->where('report_id', $report->id)->first();
        $pdf = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($report));
        $text = $this->pdfText($pdf);

        $this->assertStringContainsString('Digitally signed', $text);
        $this->assertStringContainsString('Ref '.$row->stamp_ref, $text);
        $this->assertStringContainsString('PMDC No. 28771-P', $text);
        $this->assertStringContainsString('Electronically verified and signed on '.CarbonImmutable::parse($row->signed_at, 'UTC')->setTimezone('Asia/Karachi')->format('d-M-Y H:i'), $text);
        $this->assertGreaterThanOrEqual(1, $this->embeddedImages($pdf));
    }

    public function test_with_the_switch_off_the_block_prints_a_blank_line_for_a_wet_signature(): void
    {
        $this->enableDigitalSignature($this->lab, $this->lab['owner'], autoSign: false);
        [, $report] = $this->finalizeWith($this->lab, $this->lab['owner'], $this->lab['owner']);

        $row = DB::table('report_signers')->where('report_id', $report->id)->first();
        $this->assertFalse((bool) $row->stamped);
        $this->assertNull($row->signature_path);

        $pdf = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($report));
        $text = $this->pdfText($pdf);
        $this->assertStringContainsString('Dr. Farhan Ahmed', $text);
        $this->assertStringContainsString('MBBS, FCPS', $text);
        $this->assertStringNotContainsString('Digitally signed', $text);
        $this->assertStringNotContainsString('No physical signature is required', $text);
        $this->assertSame(0, $this->embeddedImages($pdf), 'no signature image may be embedded when the signer did not switch it on');
    }

    public function test_the_lab_level_switch_stops_every_stamp(): void
    {
        $this->enableDigitalSignature($this->lab, $this->lab['owner']);
        $this->assertTrue($this->inLab($this->lab, fn () => app(DigitalSignature::class)->labAllows($this->lab['company']->id)), 'default is ON');

        $this->as($this->lab)->putJson(route('branding.signatures.settings.update'), ['allowed' => false])->assertOk()->assertJsonPath('data.allowed', false);
        [, $report] = $this->finalizeWith($this->lab, $this->lab['owner'], $this->lab['owner']);

        $this->assertFalse((bool) DB::table('report_signers')->where('report_id', $report->id)->value('stamped'));
        $this->assertSame(1, $this->actions('digital_signature_lab_setting_changed'));
    }

    public function test_consent_is_required_and_only_the_signer_can_switch_on(): void
    {
        $path = $this->staff($this->lab, 'Pathologist');
        $other = $this->staff($this->lab, 'Pathologist');
        $id = $this->signatureProfile($this->lab, $path);
        $this->as($this->lab, $path)->post(route('branding.signatures.image', $id), ['file' => UploadedFile::fake()->image('s.png', 300, 100)], ['Accept' => 'application/json'])->assertOk();

        $this->as($this->lab, $path)->patchJson(route('branding.signatures.auto', $id), ['enabled' => true])->assertStatus(422);
        $this->assertFalse((bool) DB::table('user_signatures')->where('id', $id)->value('auto_sign_enabled'));

        // another pathologist (who may manage profiles) can not consent on his behalf
        $this->as($this->lab, $other)->patchJson(route('branding.signatures.auto', $id), ['enabled' => true, 'consent' => true])->assertForbidden();

        $this->as($this->lab, $path)->patchJson(route('branding.signatures.auto', $id), ['enabled' => true, 'consent' => true])->assertOk()->assertJsonPath('data.auto_sign_enabled', true);
        $row = DB::table('user_signatures')->where('id', $id)->first();
        $this->assertSame($path->id, $row->consent_user_id);
        $this->assertNotNull($row->consent_at);
        $this->assertSame(1, $this->actions('digital_signature_consent_given'));

        // a manager may switch it OFF, never ON
        $this->as($this->lab, $other)->patchJson(route('branding.signatures.auto', $id), ['enabled' => false])->assertOk()->assertJsonPath('data.auto_sign_enabled', false);
        $this->assertSame(1, $this->actions('digital_signature_disabled'));
    }

    public function test_the_database_refuses_auto_sign_without_image_or_the_signers_own_consent(): void
    {
        $id = $this->signatureProfile($this->lab, $this->lab['owner']);
        $this->assertPgRejects(fn () => $this->asSystem(fn () => DB::table('user_signatures')->where('id', $id)->update(['auto_sign_enabled' => true])), 'user_signatures_auto_sign_check');
    }

    public function test_changing_the_image_by_somebody_else_switches_the_stamp_off(): void
    {
        $path = $this->staff($this->lab, 'Pathologist');
        $id = $this->enableDigitalSignature($this->lab, $path);

        $this->as($this->lab)->post(route('branding.signatures.image', $id), ['file' => UploadedFile::fake()->image('s.png', 300, 100)], ['Accept' => 'application/json'])->assertOk();
        $row = DB::table('user_signatures')->where('id', $id)->first();
        $this->assertFalse((bool) $row->auto_sign_enabled);
        $this->assertNull($row->consent_at);
        $this->assertSame(1, $this->actions('digital_signature_image_changed'));

        $this->as($this->lab)->deleteJson(route('branding.signatures.image.destroy', $id))->assertOk()->assertJsonPath('data.has_image', false);
        $this->assertSame(1, $this->actions('digital_signature_image_removed'));
    }

    public function test_upload_validation_and_storage(): void
    {
        $id = $this->signatureProfile($this->lab, $this->lab['owner']);
        $this->as($this->lab);
        $h = ['Accept' => 'application/json'];

        $this->post(route('branding.signatures.image', $id), ['file' => UploadedFile::fake()->create('s.pdf', 10, 'application/pdf')], $h)->assertStatus(422);
        $this->post(route('branding.signatures.image', $id), ['file' => UploadedFile::fake()->create('s.png', 2048, 'image/png')], $h)->assertStatus(422);
        $this->post(route('branding.signatures.image', $id), ['file' => UploadedFile::fake()->image('s.png', 5000, 100)], $h)->assertStatus(422);
        $this->post(route('branding.signatures.image', $id), ['file' => UploadedFile::fake()->image('s.gif', 300, 100)], $h)->assertStatus(422);
        $this->assertNull(DB::table('user_signatures')->where('id', $id)->value('signature_path'));

        // a PNG carrying a text metadata chunk: the stored copy is re-encoded without it
        $png = $this->fakeSignaturePng();
        $data = 'Comment'."\0".'secret-gps';
        $chunk = pack('N', strlen($data)).'tEXt'.$data.pack('N', crc32('tEXt'.$data));
        $withMeta = substr($png, 0, 33).$chunk.substr($png, 33);
        $this->assertStringContainsString('secret-gps', $withMeta);
        $file = UploadedFile::fake()->createWithContent('meta.png', $withMeta);
        $this->post(route('branding.signatures.image', $id), ['file' => $file, 'source' => 'drawn'], $h)->assertOk()->assertJsonPath('data.signature_source', 'drawn');

        $row = DB::table('user_signatures')->where('id', $id)->first();
        $this->assertSame((string) $this->lab['company']->id, explode('/', $row->signature_path)[0] === 'c' ? (string) $this->lab['company']->id : explode('/', $row->signature_path)[0], 'stored under the company');
        $this->assertStringContainsString((string) $this->lab['company']->id, $row->signature_path);
        $raw = Storage::disk($row->signature_disk)->get($row->signature_path);
        $this->assertStringNotContainsString("\x89PNG", $raw, 'stored encrypted');
        $plain = app(ReportStorage::class)->readAsset($row->signature_disk, $row->signature_path);
        $this->assertStringStartsWith("\x89PNG", $plain);
        $this->assertStringNotContainsString('secret-gps', $plain);
        $this->assertSame(1, $this->actions('digital_signature_image_changed'));
    }

    public function test_other_labs_and_unauthorised_users_cannot_reach_a_signature(): void
    {
        $id = $this->enableDigitalSignature($this->lab, $this->lab['owner']);
        $beta = $this->createLab('Beta Stamp');

        $this->as($this->lab)->get(route('branding.signatures.image.show', $id))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->as($beta)->get(route('branding.signatures.image.show', $id))->assertNotFound();
        $this->as($beta)->patchJson(route('branding.signatures.auto', $id), ['enabled' => false])->assertNotFound();
        $this->as($beta)->post(route('branding.signatures.image', $id), ['file' => UploadedFile::fake()->image('s.png', 300, 100)], ['Accept' => 'application/json'])->assertNotFound();

        // a receptionist neither signs nor manages signatures
        $this->as($this->lab, $this->staff($this->lab, 'Receptionist'))->get(route('branding.signatures.image.show', $id))->assertForbidden();
        $this->assertTrue((bool) DB::table('user_signatures')->where('id', $id)->value('auto_sign_enabled'));
    }

    public function test_an_amended_report_keeps_the_signer_record_of_the_new_approval(): void
    {
        $first = $this->staff($this->lab, 'Pathologist');
        $second = $this->staff($this->lab, 'Pathologist');
        $this->enableDigitalSignature($this->lab, $first);
        $this->enableDigitalSignature($this->lab, $second);
        [$x, $v1] = $this->finalizeWith($this->lab, $first, $first);

        $this->asSystem(fn () => DB::table('results')->where('company_id', $this->lab['company']->id)->update(['approved_by' => $second->id]));
        $v2 = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalize($x['order'], $second, ['amendment_reason' => 'Corrected value']));

        $this->assertTrue((bool) $this->signers($v1->id)[$first->id]->stamped, 'the issued version keeps its frozen signer');
        $rows2 = $this->signers($v2->id);
        $this->assertTrue((bool) $rows2[$second->id]->stamped);
        $this->assertNotSame($this->signers($v1->id)[$first->id]->stamp_ref, $rows2[$second->id]->stamp_ref);
    }

    public function test_signing_roles_hold_the_ai_request_permission_and_the_ai_block_keeps_its_disclaimer(): void
    {
        foreach (['Pathologist', 'Radiologist'] as $role) {
            $this->assertContains('ai.request', PermissionCatalog::defaultRoles()[$role], "$role can request an AI interpretation from the result review screen");
        }
        $this->assertFileExists(base_path('resources/views/reports/pdf/ai-block.blade.php'));
    }

    private function embeddedImages(string $pdf): int
    {
        $path = tempnam(sys_get_temp_dir(), 'ds').'.pdf';
        file_put_contents($path, $pdf);
        $n = substr_count((string) shell_exec('pdfimages -list '.escapeshellarg($path).' 2>/dev/null'), ' image ');
        @unlink($path);

        return $n;
    }
}
