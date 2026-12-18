<?php

namespace Tests\Feature\Sms;

use App\Jobs\Reports\SendReportDeliveryJob;
use App\Services\ReportAccessService;
use App\Services\Reports\Delivery\ReportDeliveryService;
use App\Services\Reports\Delivery\RetryableDeliveryException;
use App\Services\Sms\SmsGatewayProvider;
use App\Services\Sms\SmsOptOuts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** Settings > SMS gateway (permissions, saving, test send, opt-outs) and a real report SMS going through the HTTP driver end to end. */
class SmsSettingsAndDeliveryTest extends TestCase
{
    use BuildsReportFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        Cache::flush();
        Http::preventStrayRequests();
        $this->lab = $this->createLab('Noor Diagnostics');
        config(['sms.driver' => 'http', 'sms.sender' => null, 'sms.http.url' => 'https://8.8.8.8/api/send', 'sms.http.headers' => '{"X-Api-Key":"k_live_secret_value"}',
            'sms.http.message_id_path' => 'id', 'sms.http.backoff_ms' => [0, 0], 'sms.http.allow_private_hosts' => false, 'reports.delivery.backoff' => [1, 2, 3], 'reports.delivery.tries' => 3]);
    }

    public function test_permissions(): void
    {
        $recep = $this->staff($this->lab, 'Receptionist');
        $this->actingAs($recep)->getJson('/settings/integrations/sms/status')->assertForbidden();
        $this->flushSession();
        $this->actingAs($this->lab['owner'])->get('/settings/integrations/sms')->assertOk();
        $this->getJson('/settings/integrations/sms/status')->assertOk();
    }

    public function test_status_never_reveals_the_gateway_secret_or_path(): void
    {
        $res = $this->actingAs($this->lab['owner'])->getJson('/settings/integrations/sms/status')->assertOk();
        $raw = $res->getContent();
        $this->assertStringNotContainsString('k_live_secret_value', $raw);
        $this->assertStringNotContainsString('/api/send', $raw);
        $res->assertJsonPath('data.mode', 'http')->assertJsonPath('data.gateway.host', 'https://8.8.8.8');
        $this->assertSame(['SMS_DRIVER', 'SMS_HTTP_URL', 'SMS_HTTP_HEADERS', 'SMS_SENDER'], array_column($res->json('data.env'), 'name'));
    }

    public function test_settings_are_validated_saved_and_audited(): void
    {
        $this->actingAs($this->lab['owner']);
        $this->putJson('/settings/integrations/sms', ['enabled' => true, 'sender_id' => 'ab'])->assertStatus(422)->assertJsonValidationErrors('sender_id');
        $this->putJson('/settings/integrations/sms', ['enabled' => true, 'sender_id' => 'NOOR<script>'])->assertStatus(422);
        $this->putJson('/settings/integrations/sms', ['enabled' => true, 'sender_id' => 'NOORLAB', 'templates' => ['en' => ['test' => 'Hi {nope}']]])->assertStatus(422);
        $this->putJson('/settings/integrations/sms', ['enabled' => false, 'sender_id' => 'NOORLAB', 'templates' => ['ur' => ['test' => '{lab}: آزمائش']]])->assertOk()
            ->assertJsonPath('data.settings.sender_id', 'NOORLAB')->assertJsonPath('data.settings.enabled', false)->assertJsonPath('data.templates.effective.ur.test', '{lab}: آزمائش');
        $this->assertTrue(DB::table('audit_logs')->where('company_id', $this->lab['company']->id)->where('auditable_type', 'sms_settings')->exists());
    }

    public function test_test_send_succeeds_records_a_log_and_uses_the_company_sender_and_language(): void
    {
        Http::fake(['*' => Http::response(['id' => 'MSG-77'], 200)]);
        $this->actingAs($this->lab['owner']);
        $this->putJson('/settings/integrations/sms', ['enabled' => true, 'sender_id' => 'NOORLAB'])->assertOk();

        $res = $this->postJson('/settings/integrations/sms/test', ['phone' => '0300 1234567', 'locale' => 'ur'])->assertOk();
        $res->assertJsonPath('data.ok', true)->assertJsonPath('data.mode', 'http')->assertJsonPath('data.encoding', 'UCS-2')->assertJsonPath('data.provider_ref', 'MSG-77');
        Http::assertSent(function (Request $r) {
            $b = json_decode($r->body(), true);

            return $b['to'] === '923001234567' && $b['sender'] === 'NOORLAB' && str_contains($b['message'], 'Noor Diagnostics') && str_contains($b['message'], 'آزمائشی') && $r->hasHeader('X-Api-Key', 'k_live_secret_value');
        });

        $log = DB::table('notification_logs')->where('company_id', $this->lab['company']->id)->where('channel', 'sms')->first();
        $this->assertSame(['sent', 'accepted', 'sms_test'], [$log->status, $log->provider_status, $log->template]);
        $this->assertStringNotContainsString('3001234567', (string) $log->recipient, 'recipient is stored masked');
        $this->assertSame('MSG-77', $log->provider_ref);

        $this->postJson('/settings/integrations/sms/test', ['phone' => 'abc', 'locale' => 'en'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->postJson('/settings/integrations/sms/test', ['phone' => '03001234567', 'locale' => 'fr'])->assertStatus(422);
    }

    public function test_test_send_reports_gateway_failures_without_leaking_anything(): void
    {
        Http::fake(['*' => Http::sequence()->push(['error' => 'bad key'], 401)->push('down', 503)->push('down', 503)->push('down', 503)]);
        $this->actingAs($this->lab['owner']);
        $res = $this->postJson('/settings/integrations/sms/test', ['phone' => '03001234567', 'locale' => 'en'])->assertStatus(422);
        $res->assertJsonPath('data.ok', false);
        $this->assertStringContainsString('HTTP 401', $res->json('data.error'));
        $this->assertStringNotContainsString('k_live_secret_value', $res->getContent());
        $this->assertSame('rejected', DB::table('notification_logs')->where('company_id', $this->lab['company']->id)->value('provider_status'));

        $this->postJson('/settings/integrations/sms/test', ['phone' => '03001234567', 'locale' => 'en'])->assertStatus(422)->assertJsonPath('data.ok', false);
        $this->assertContains('unavailable', DB::table('notification_logs')->pluck('provider_status')->all());
    }

    public function test_test_send_with_the_default_log_driver_sends_nothing_to_the_network(): void
    {
        config(['sms.driver' => 'log']);
        $this->actingAs($this->lab['owner'])->postJson('/settings/integrations/sms/test', ['phone' => '03001234567', 'locale' => 'en'])->assertOk()->assertJsonPath('data.mode', 'log');
        Http::assertNothingSent();
    }

    public function test_opt_outs_can_be_added_listed_and_resumed_and_block_sending(): void
    {
        Http::fake(['*' => Http::response(['id' => 'x'], 200)]);
        $this->actingAs($this->lab['owner']);
        $res = $this->postJson('/settings/integrations/sms/opt-outs', ['phone' => '+92 300 1234567'])->assertCreated();
        $this->assertCount(1, $res->json('data.opt_outs'));
        $id = $res->json('data.opt_outs.0.id');
        $this->assertStringNotContainsString('1234567', $res->json('data.opt_outs.0.phone'));

        $this->postJson('/settings/integrations/sms/test', ['phone' => '03001234567', 'locale' => 'en'])->assertStatus(422);
        Http::assertNothingSent();

        $this->deleteJson("/settings/integrations/sms/opt-outs/{$id}")->assertOk();
        $this->deleteJson("/settings/integrations/sms/opt-outs/{$id}")->assertNotFound();
        $this->postJson('/settings/integrations/sms/test', ['phone' => '03001234567', 'locale' => 'en'])->assertOk();
    }

    public function test_opt_outs_of_another_company_cannot_be_touched(): void
    {
        $other = $this->createLab('Other');
        app(SmsOptOuts::class)->optOut($other['company']->id, '923001234567');
        $id = DB::table('sms_opt_outs')->where('company_id', $other['company']->id)->value('id');
        $this->actingAs($this->lab['owner'])->deleteJson("/settings/integrations/sms/opt-outs/{$id}")->assertNotFound();
        $this->assertNull(DB::table('sms_opt_outs')->where('id', $id)->value('resumed_at'));
    }

    // ---- report delivery end to end ---------------------------------------------------------------------------------------------------

    private function work(string $id): bool
    {
        try {
            (new SendReportDeliveryJob($id))->forTenant($this->lab['company']->id)->handle(app(ReportDeliveryService::class), app(ReportAccessService::class));
        } catch (RetryableDeliveryException) {
            return true;
        }

        return false;
    }

    public function test_a_report_sms_goes_out_through_the_http_gateway_and_is_recorded(): void
    {
        Http::fake(['*' => Http::response(['id' => 'R-9'], 200)]);
        $x = $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567']);
        $res = $this->actingAs($this->lab['owner'])->postJson(route('reports.deliveries.store', ['labReport' => $x['report']->id]), ['channel' => 'sms'])->assertCreated();

        $d = DB::table('report_deliveries')->where('id', $res->json('data.id'))->first();
        $this->assertSame('sent', $d->status);
        Http::assertSent(function (Request $r) {
            $b = json_decode($r->body(), true);

            return $b['to'] === '923001234567' && str_contains($b['message'], '/v/') && ! str_contains($b['message'], 'Ayesha');
        });
        $log = DB::table('notification_logs')->where('company_id', $this->lab['company']->id)->where('channel', 'sms')->first();
        $this->assertSame(['sent', 'accepted', 'R-9'], [$log->status, $log->provider_status, $log->provider_ref]);
    }

    public function test_gateway_outage_queues_a_retry_then_a_permanent_refusal_fails_the_delivery(): void
    {
        Queue::fake(); // run the job by hand, the way a worker would
        $x = $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567']);
        $url = route('reports.deliveries.store', ['labReport' => $x['report']->id]);

        Http::fake(['*' => Http::sequence()->push('down', 503)->push('down', 503)->push('down', 503)->push(['error' => 'sender not approved'], 400)]);
        $this->actingAs($this->lab['owner']);
        $id = $this->postJson($url, ['channel' => 'sms'])->assertCreated()->json('data.id');
        $this->assertTrue($this->work($id), 'an outage asks the queue for a retry');
        $this->assertSame('queued', DB::table('report_deliveries')->where('id', $id)->value('status'), 'an outage is neither a success nor a final failure');

        $id2 = $this->postJson($url, ['channel' => 'sms'])->assertCreated()->json('data.id');
        $this->assertFalse($this->work($id2));
        $d2 = DB::table('report_deliveries')->where('id', $id2)->first();
        $this->assertSame('failed', $d2->status);
        $this->assertStringContainsString('HTTP 400', (string) $d2->last_error);
        $this->assertSame('rejected', DB::table('notification_logs')->where('id', $d2->notification_log_id)->value('provider_status'));
    }

    public function test_opted_out_patient_gets_no_report_sms(): void
    {
        Http::fake();
        app(SmsOptOuts::class)->optOut($this->lab['company']->id, '923001234567');
        $x = $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567']);
        $id = $this->actingAs($this->lab['owner'])->postJson(route('reports.deliveries.store', ['labReport' => $x['report']->id]), ['channel' => 'sms'])->assertCreated()->json('data.id');
        $this->assertSame('failed', DB::table('report_deliveries')->where('id', $id)->value('status'));
        Http::assertNothingSent();
        $this->assertSame(SmsGatewayProvider::class, config('reports.sms.provider_class'));
    }
}
