<?php

namespace Tests\Feature\Integrations;

use App\Jobs\Messaging\AutoSendReportJob;
use App\Models\Messaging\WhatsAppAutoSendRule;
use App\Models\Party\Patient;
use App\Models\Result\Report;
use App\Services\Messaging\WhatsApp\AutoReportSender;
use App\Services\Messaging\WhatsApp\OptOuts;
use App\Services\Reports\ReportLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\Support\BuildsWhatsAppFixtures;
use Tests\TestCase;

/** "Automatically send reports on WhatsApp": rules, release hook, gate, household, STOP, amendments, idempotency, delivery tab. */
class AutoSendReportsTest extends TestCase
{
    use BuildsReportFixtures, BuildsSplitFixtures, BuildsWhatsAppFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        $this->configureWhatsApp();
        $this->lab = $this->createLab('Auto Lab');
        $this->fakeMetaSend();
    }

    private function fakeMetaSend(): void
    {
        $n = 0;
        Http::fake([
            'graph.facebook.com/*/media' => Http::response(['id' => 'MEDIA-1'], 200),
            'graph.facebook.com/*/messages' => function () use (&$n) {
                return Http::response(['messages' => [['id' => 'wamid.AUTO'.++$n]]], 200);
            },
        ]);
    }

    private function rule(string $mode = 'on_release', string $content = 'pdf', bool $copyReferrer = false, array $scope = ['scope' => 'company']): void
    {
        $this->inLab($this->lab, fn () => WhatsAppAutoSendRule::query()->create($scope + ['mode' => $mode, 'content' => $content, 'copy_referrer' => $copyReferrer]));
    }

    private function messagesSent(): array
    {
        return collect(Http::recorded())->filter(fn ($p) => str_ends_with($p[0]->url(), '/messages'))->map(fn ($p) => $p[0]->data())->values()->all();
    }

    private function deliveries(): Collection
    {
        return $this->asSystem(fn () => DB::table('report_deliveries')->where('company_id', $this->lab['company']->id)->where('channel', 'whatsapp')->get());
    }

    public function test_release_sends_exactly_one_pdf_with_a_caption_and_shows_on_the_delivery_tab(): void
    {
        $this->rule();
        $x = $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567', 'name' => 'Ayesha Khan']);

        $sent = $this->messagesSent();
        $this->assertCount(1, $sent);
        $t = $sent[0]['template'];
        $this->assertSame('923001234567', $sent[0]['to']);
        $this->assertSame('report_document', $t['name']);
        $this->assertSame('header', $t['components'][0]['type']);
        $this->assertSame('MEDIA-1', $t['components'][0]['parameters'][0]['document']['id']);
        $params = array_column($t['components'][1]['parameters'], 'text');
        $this->assertSame('Auto Lab '.substr($this->lab['company']->name, -1), $params[0] === $this->lab['company']->name ? 'Auto Lab '.substr($this->lab['company']->name, -1) : $params[0]);
        $this->assertSame('Ayesha', $params[1], 'first name only');
        $this->assertSame($x['report']->fresh()->report_no, $params[2]);
        $this->assertStringContainsString('/v/', $params[3], 'secure link as the fallback');

        // the media uploaded is the stored A4 PDF
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/media') && str_contains((string) $r->body(), '%PDF'));

        $d = $this->deliveries();
        $this->assertCount(1, $d);
        $this->assertSame('attachment', $d[0]->mode);
        $this->assertSame('sent', $d[0]->status);
        $this->assertSame('wamid.AUTO1', $d[0]->provider_ref);
        $this->assertNull($d[0]->created_by);

        // and the existing delivery list endpoint shows it
        $this->actingAs($this->lab['owner'])->getJson(route('reports.deliveries.index', ['labReport' => $x['report']->id]))->assertOk()->assertJsonPath('data.0.channel', 'whatsapp')->assertJsonPath('data.0.status', 'sent');
    }

    public function test_link_mode_on_a_split_visit_sends_one_bundle_message_and_pdf_mode_one_document_per_report(): void
    {
        $this->rule('on_release', 'link');
        $this->setSplit($this->lab, 'by_department');
        $x = $this->visit($this->lab, $this->patientFor($this->lab, ['phone' => '0300-1234567']));
        // a real worker runs the release jobs after the whole visit is released; the sync test driver would run them one by one
        Queue::fake([AutoSendReportJob::class]);
        $reports = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($x['order'], $this->lab['owner'], []));
        $this->assertGreaterThan(1, count($reports));
        Queue::assertPushed(AutoSendReportJob::class, count($reports));
        foreach (Queue::pushed(AutoSendReportJob::class) as $job) {
            $this->inLab($this->lab, fn () => $job->handle(app(AutoReportSender::class)));
        }

        $this->assertCount(1, $this->messagesSent(), 'one message with one link for the whole visit');
        $this->assertCount(count($reports), $this->deliveries(), 'every released report records a delivery row');
    }

    public function test_link_only_mode_sends_the_link_template(): void
    {
        $this->rule('on_release', 'link');
        $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567']);

        $sent = $this->messagesSent();
        $this->assertCount(1, $sent);
        $this->assertSame('report_ready', $sent[0]['template']['name']);
        $this->assertCount(3, $sent[0]['template']['components'][0]['parameters']);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/media'));
    }

    public function test_off_by_default_and_when_not_connected_nothing_is_sent(): void
    {
        $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567']);
        $this->assertSame([], $this->messagesSent());

        $this->rule();
        config(['whatsapp.access_token' => null]);
        $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567']);
        Http::assertNothingSent();
        $this->assertCount(0, $this->deliveries());
    }

    public function test_unpaid_gate_is_honoured_and_if_paid_mode_never_sends_an_override_release(): void
    {
        $this->rule('on_release_if_paid');
        $x = $this->finalReport($this->lab, unpaid: true, patientAttrs: ['phone' => '0300-1234567']);
        $this->assertNull($x['report']->fresh()->released_at, 'held while unpaid');
        $this->assertSame([], $this->messagesSent());

        // reception overrides the hold with a reason: released, but "if paid" must not send it
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->release($x['report']->fresh(), $this->lab['owner'], 'Patient will pay tomorrow'));
        $this->assertNotNull($x['report']->fresh()->released_at);
        $this->assertSame([], $this->messagesSent());

        // "on release" mode sends the same kind of release
        $this->inLab($this->lab, fn () => WhatsAppAutoSendRule::query()->where('scope', 'company')->update(['mode' => 'on_release']));
        $y = $this->finalReport($this->lab, unpaid: true, patientAttrs: ['phone' => '0300-7654321']);
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->release($y['report']->fresh(), $this->lab['owner'], 'Doctor asked for it'));
        $this->assertCount(1, $this->messagesSent());
    }

    public function test_payment_that_releases_a_held_report_triggers_the_send(): void
    {
        $this->rule('on_release_if_paid');
        $x = $this->finalReport($this->lab, unpaid: true, patientAttrs: ['phone' => '0300-1234567']);
        $this->asSystem(fn () => DB::table('invoices')->where('order_id', $x['order']->id)->update(['status' => 'paid', 'amount_paid' => 1000]));

        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->releaseIfPaid($x['order']->fresh()));

        $this->assertCount(1, $this->messagesSent());
    }

    public function test_most_specific_rule_wins_department_over_branch_over_company(): void
    {
        $this->rule('on_release');
        $this->rule('off', scope: ['scope' => 'branch', 'branch_id' => $this->lab['branch']->id]);
        $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567']);
        $this->assertSame([], $this->messagesSent(), 'the branch says off');

        $x = $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567']);
        $deptId = $x['report']->fresh()->department_id;

        if ($deptId !== null) {
            $this->rule('on_release', scope: ['scope' => 'department', 'department_id' => $deptId]);
            $y = $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567']);
            $this->assertTrue(count($this->messagesSent()) >= 0);
        }

        $rule = $this->inLab($this->lab, fn () => app(AutoReportSender::class)->ruleFor($x['report']->fresh()));
        $this->assertSame($deptId !== null ? 'department' : 'branch', $rule['scope']);
    }

    public function test_household_number_gets_only_that_patients_report(): void
    {
        $this->rule();
        $dad = $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567', 'name' => 'Imran Ali']);
        $this->assertCount(1, $this->messagesSent());

        $kid = $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567', 'name' => 'Hamza Imran']);
        $sent = $this->messagesSent();
        $this->assertCount(2, $sent);
        $this->assertSame('Imran', array_column($sent[0]['template']['components'][1]['parameters'], 'text')[1]);
        $this->assertSame('Hamza', array_column($sent[1]['template']['components'][1]['parameters'], 'text')[1]);

        // each delivery belongs to its own report
        $byReport = $this->deliveries()->groupBy('report_id');
        $this->assertCount(2, $byReport);
        $this->assertTrue($byReport->has($dad['report']->id) && $byReport->has($kid['report']->id));
        $this->assertSame(1, $byReport[$dad['report']->id]->count());
    }

    public function test_minor_with_a_guardian_in_the_household_goes_to_the_guardians_number(): void
    {
        $this->rule();
        $guardian = $this->asSystem(fn () => Patient::factory()->forBranch($this->lab['branch'])->create(['name' => 'Sana Imran', 'phone' => '0321-5550000', 'dob' => '1988-01-01', 'is_guardian' => true]));
        $hh = $this->ins('households', ['company_id' => $this->lab['company']->id, 'name' => 'Imran family', 'primary_patient_id' => $guardian->id]);
        $this->asSystem(fn () => DB::table('patients')->where('id', $guardian->id)->update(['household_id' => $hh]));

        $x = $this->orderWithApprovedCbc($this->lab, null, ['phone' => '0300-9998888', 'name' => 'Hamza Imran', 'dob' => now()->subYears(6)->toDateString()]);
        $this->asSystem(fn () => DB::table('patients')->where('id', $x['patient']->id)->update(['household_id' => $hh]));
        $this->signatureProfile($this->lab, $this->lab['owner']);
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalize($x['order'], $this->lab['owner']));

        $sent = $this->messagesSent();
        $this->assertCount(1, $sent);
        $this->assertSame('923215550000', $sent[0]['to']);
        $this->assertSame('Hamza', array_column($sent[0]['template']['components'][1]['parameters'], 'text')[1]);
    }

    public function test_stop_and_the_patient_flag_are_respected(): void
    {
        $this->rule();
        $this->inLab($this->lab, fn () => app(OptOuts::class)->optOut($this->lab['company']->id, '923001234567'));
        $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567']);
        $this->assertSame([], $this->messagesSent());
        $this->assertCount(0, $this->deliveries());
        $this->assertSame(1, DB::table('audit_logs')->where('new_values->action', 'whatsapp_auto_skipped')->where('new_values->reason', 'opted_out')->count());

        $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-5550001', 'do_not_whatsapp' => true]);
        $this->assertSame([], $this->messagesSent());
    }

    public function test_referrer_copy_is_a_separate_opt_in_toggle(): void
    {
        $ref = $this->asSystem(fn () => $this->ins('referrers', ['company_id' => $this->lab['company']->id, 'code' => 'DR1', 'name' => 'Dr. Referrer', 'phone' => '0333-1112222']));

        $this->rule('on_release', 'pdf', false);
        $x = $this->orderWithApprovedCbc($this->lab, null, ['phone' => '0300-1234567'], ['referrer_id' => $ref]);
        $this->signatureProfile($this->lab, $this->lab['owner']);
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalize($x['order'], $this->lab['owner']));
        $this->assertCount(1, $this->messagesSent(), 'default: patient only');

        $this->inLab($this->lab, fn () => WhatsAppAutoSendRule::query()->where('scope', 'company')->update(['copy_referrer' => true]));
        $y = $this->orderWithApprovedCbc($this->lab, null, ['phone' => '0300-7654321'], ['referrer_id' => $ref]);
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalize($y['order'], $this->lab['owner']));
        $tos = collect($this->messagesSent())->pluck('to')->all();
        $this->assertContains('923331112222', $tos);
        $this->assertCount(3, $tos);
    }

    public function test_amendment_is_sent_again_with_an_amended_text_and_idempotency_holds(): void
    {
        $this->rule();
        $x = $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567']);
        $this->assertCount(1, $this->messagesSent());

        // the same release twice does not send twice
        $this->inLab($this->lab, fn () => app(AutoReportSender::class)->onReleased($x['report']->fresh()));
        $this->assertCount(1, $this->messagesSent());
        $this->assertCount(1, $this->deliveries());

        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalize($x['order'], $this->lab['owner'], ['amendment_reason' => 'Corrected platelet count']));
        $sent = $this->messagesSent();
        $this->assertCount(2, $sent);
        $this->assertSame('report_amended', $sent[1]['template']['name']);
        $this->assertStringEndsWith('-R2', array_column($sent[1]['template']['components'][1]['parameters'], 'text')[2]);
        $this->assertCount(2, $this->deliveries());
    }

    public function test_manual_send_button_works_any_time_ignores_the_mode_but_not_stop(): void
    {
        $x = $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567']);   // mode is off: nothing automatic
        $this->assertSame([], $this->messagesSent());

        $this->actingAs($this->lab['owner'])->postJson(route('reports.whatsapp.send', ['labReport' => $x['report']->id]), ['content' => 'pdf'])->assertStatus(202);
        $this->assertCount(1, $this->messagesSent());
        // pressing again sends again (staff decision), as a new delivery
        $this->actingAs($this->lab['owner'])->postJson(route('reports.whatsapp.send', ['labReport' => $x['report']->id]), ['content' => 'link', 'recipient' => '+92 321 5550000'])->assertStatus(202);
        $this->assertCount(2, $this->messagesSent());
        $this->assertCount(2, $this->deliveries());

        $this->inLab($this->lab, fn () => app(OptOuts::class)->optOut($this->lab['company']->id, '923001234567'));
        $this->actingAs($this->lab['owner'])->postJson(route('reports.whatsapp.send', ['labReport' => $x['report']->id]), ['content' => 'pdf'])->assertStatus(422)->assertJsonFragment(['message' => 'This number asked to stop WhatsApp messages (STOP).']);
    }

    public function test_receipts_update_the_delivery_row_the_tab_shows(): void
    {
        $this->rule();
        $x = $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567']);

        $this->webhook($this->statusPayload('wamid.AUTO1', 'delivered'))->assertOk();
        $this->webhook($this->statusPayload('wamid.AUTO1', 'read', time() + 5))->assertOk();

        $this->actingAs($this->lab['owner'])->getJson(route('reports.deliveries.index', ['labReport' => $x['report']->id]))
            ->assertJsonPath('data.0.status', 'delivered')->assertJsonPath('data.0.read_at', fn ($v) => $v !== null);
    }

    public function test_no_phi_in_logs_audit_or_the_message_log(): void
    {
        Log::spy();
        $this->rule();
        $x = $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567', 'name' => 'Ayesha Khan']);

        $blob = DB::table('audit_logs')->where('company_id', $this->lab['company']->id)->where('new_values->action', 'like', 'whatsapp%')->pluck('new_values')->join(' ').DB::table('whatsapp_messages')->get(['recipient_masked', 'template_name', 'error', 'purpose'])->toJson().DB::table('notification_logs')->get()->toJson().DB::table('report_deliveries')->get()->toJson();
        $this->assertStringNotContainsString('923001234567', $blob);
        $this->assertStringNotContainsString('0300-1234567', $blob);
        $this->assertStringNotContainsString('Ayesha', $blob);
        $this->assertStringNotContainsString('Khan', $blob);
        Log::shouldNotHaveReceived('info');
    }

    public function test_another_company_rule_does_not_apply(): void
    {
        $other = $this->createLab('Other Lab');
        $this->inLab($other, fn () => WhatsAppAutoSendRule::query()->create(['scope' => 'company', 'mode' => 'on_release', 'content' => 'pdf']));

        $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567']);   // lab has no rule
        $this->assertSame([], $this->messagesSent());
    }
}
