<?php

namespace Tests\Feature\Integrations;

use App\Models\Messaging\WhatsAppMessage;
use App\Services\Messaging\WhatsApp\OptOuts;
use App\Services\Messaging\WhatsApp\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsWhatsAppFixtures;
use Tests\TestCase;

/** GET challenge, X-Hub-Signature-256, idempotent status receipts, inbound STOP, tenant isolation. */
class WhatsAppWebhookTest extends TestCase
{
    use BuildsReportFixtures, BuildsWhatsAppFixtures, RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureWhatsApp();
        $this->a = $this->createLab('Lab A');
        $this->b = $this->createLab('Lab B');
    }

    private function settings(array $lab, array $attrs = []): void
    {
        $this->ins('whatsapp_settings', ['company_id' => $lab['company']->id, 'templates' => '{}'] + $attrs);
    }

    // ---- GET handshake -----------------------------------------------------------------------------------------------------

    public function test_get_challenge_is_echoed_only_with_the_right_verify_token(): void
    {
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verify-me-please&hub.challenge=1158201444')->assertOk()->assertSeeText('1158201444', false);
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1158201444')->assertForbidden();
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.challenge=1')->assertForbidden();
        $this->get('/webhooks/whatsapp?hub.mode=unsubscribe&hub.verify_token=verify-me-please&hub.challenge=1')->assertForbidden();

        config(['whatsapp.verify_token' => null]);
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=&hub.challenge=1')->assertForbidden();
    }

    // ---- signature -----------------------------------------------------------------------------------------------------------

    public function test_forged_missing_or_wrong_secret_signatures_are_rejected_and_nothing_changes(): void
    {
        $id = $this->sentMessage($this->a, 'wamid.F1');
        $payload = $this->statusPayload('wamid.F1', 'delivered');

        $this->webhook($payload, signatureOverride: 'sha256='.str_repeat('a', 64))->assertForbidden();
        $this->webhook($payload, secret: 'another-secret')->assertForbidden();
        $this->webhook($payload, signatureOverride: '')->assertForbidden();
        $this->webhook($payload, signatureOverride: 'sha1='.hash_hmac('sha1', json_encode($payload), $this->appSecret))->assertForbidden();

        // a valid signature over a DIFFERENT body (tampered after signing)
        $raw = json_encode($payload);
        $this->call('POST', '/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw.' ', $this->appSecret)], $raw)->assertForbidden();

        $this->assertSame('sent', $this->message($id)->status);
        $this->assertSame(0, DB::table('whatsapp_webhook_events')->count());
    }

    public function test_without_an_app_secret_every_post_is_refused(): void
    {
        config(['whatsapp.app_secret' => null]);
        $this->webhook($this->statusPayload('wamid.X', 'sent'), secret: '')->assertForbidden();
    }

    public function test_webhook_needs_no_session_and_no_csrf_token_but_is_not_a_get_for_posts(): void
    {
        $this->webhook(['object' => 'page', 'entry' => []])->assertOk();   // valid signature, other Meta product: acknowledged, ignored
        $this->assertSame(0, DB::table('sessions')->count());
    }

    // ---- delivery receipts ---------------------------------------------------------------------------------------------------

    public function test_status_receipts_update_the_message_and_never_go_backwards(): void
    {
        $id = $this->sentMessage($this->a, 'wamid.S1');
        $t = 1_800_000_000;

        $this->webhook($this->statusPayload('wamid.S1', 'delivered', $t))->assertOk();
        $m = $this->message($id);
        $this->assertSame('delivered', $m->status);
        $this->assertNotNull($m->delivered_at);

        $this->webhook($this->statusPayload('wamid.S1', 'read', $t + 60))->assertOk();
        $this->assertSame('read', $this->message($id)->status);
        $this->assertNotNull($this->message($id)->read_at);

        // late "sent" and a late "delivered" with another timestamp must not downgrade "read"
        $this->webhook($this->statusPayload('wamid.S1', 'sent', $t - 60))->assertOk();
        $this->webhook($this->statusPayload('wamid.S1', 'delivered', $t + 5))->assertOk();
        $this->assertSame('read', $this->message($id)->status);

        // a failure receipt after delivery cannot undo it
        $this->webhook($this->statusPayload('wamid.S1', 'failed', $t + 90, [['code' => 131026, 'title' => 'x']]))->assertOk();
        $this->assertSame('read', $this->message($id)->status);
    }

    public function test_replaying_the_same_event_is_a_no_op(): void
    {
        $id = $this->sentMessage($this->a, 'wamid.R1');
        $payload = $this->statusPayload('wamid.R1', 'delivered', 1_800_000_000);

        $this->webhook($payload)->assertOk();
        $events = DB::table('whatsapp_webhook_events')->count();
        $before = $this->message($id);
        $auditBefore = DB::table('audit_logs')->where('auditable_id', $id)->count();

        $this->travel(5)->minutes();
        $this->webhook($payload)->assertOk();
        $this->webhook($payload)->assertOk();

        $this->assertSame($events, DB::table('whatsapp_webhook_events')->count());
        $this->assertEquals($before->delivered_at, $this->message($id)->delivered_at);
        $this->assertSame($auditBefore, DB::table('audit_logs')->where('auditable_id', $id)->count(), 'a replay must not create more audit rows');
    }

    public function test_failed_receipt_records_a_plain_english_reason_and_fails_the_report_delivery(): void
    {
        $id = $this->sentMessage($this->a, 'wamid.FAIL');
        $logId = $this->ins('notification_logs', ['company_id' => $this->a['company']->id, 'channel' => 'whatsapp', 'recipient' => '923*****67', 'status' => 'sent', 'provider_ref' => 'wamid.FAIL']);
        $reportId = $this->reportRowFor($this->a);
        $dId = $this->ins('report_deliveries', ['company_id' => $this->a['company']->id, 'report_id' => $reportId, 'channel' => 'whatsapp', 'recipient' => '923*****67', 'recipient_encrypted' => encrypt('923001234567'), 'status' => 'sent', 'provider_ref' => 'wamid.FAIL', 'mode' => 'link', 'notification_log_id' => $logId]);

        $this->webhook($this->statusPayload('wamid.FAIL', 'failed', null, [['code' => 131026, 'title' => 'Message undeliverable', 'message' => 'Message undeliverable']]))->assertOk();

        $m = $this->message($id);
        $this->assertSame('failed', $m->status);
        $this->assertSame('131026', $m->error_code);
        $this->assertStringContainsString('not on WhatsApp', $m->error);
        $this->assertSame('failed', DB::table('notification_logs')->where('id', $logId)->value('status'));
        $d = DB::table('report_deliveries')->where('id', $dId)->first();
        $this->assertSame('failed', $d->status);
        $this->assertStringContainsString('not on WhatsApp', $d->last_error);
    }

    public function test_delivered_and_read_receipts_reach_the_notification_log_and_the_report_delivery(): void
    {
        $this->sentMessage($this->a, 'wamid.D1');
        $logId = $this->ins('notification_logs', ['company_id' => $this->a['company']->id, 'channel' => 'whatsapp', 'recipient' => '923*****67', 'status' => 'sent', 'provider_ref' => 'wamid.D1']);
        $dId = $this->ins('report_deliveries', ['company_id' => $this->a['company']->id, 'report_id' => $this->reportRowFor($this->a), 'channel' => 'whatsapp', 'recipient' => '923*****67', 'recipient_encrypted' => encrypt('x'), 'status' => 'sent', 'provider_ref' => 'wamid.D1', 'mode' => 'link', 'notification_log_id' => $logId]);

        $this->webhook($this->statusPayload('wamid.D1', 'delivered', 1_800_000_000))->assertOk();
        $this->webhook($this->statusPayload('wamid.D1', 'read', 1_800_000_100))->assertOk();

        $log = DB::table('notification_logs')->where('id', $logId)->first();
        $this->assertSame('delivered', $log->status);
        $this->assertSame('read', $log->provider_status);
        $this->assertNotNull($log->delivered_at);
        $this->assertNotNull($log->read_at);
        $this->assertSame('delivered', DB::table('report_deliveries')->where('id', $dId)->value('status'));
    }

    public function test_unknown_message_ids_are_acknowledged_and_ignored(): void
    {
        $this->webhook($this->statusPayload('wamid.UNKNOWN', 'delivered'))->assertOk();
        $this->assertSame(0, DB::table('whatsapp_messages')->where('provider_ref', 'wamid.UNKNOWN')->count());
    }

    public function test_a_receipt_only_touches_the_company_that_owns_the_message(): void
    {
        $ida = $this->sentMessage($this->a, 'wamid.OWN', '03001234567');
        $idb = $this->sentMessage($this->b, 'wamid.OWN2', '03001234567');
        $this->webhook($this->statusPayload('wamid.OWN', 'read'))->assertOk();

        $this->assertSame('read', $this->message($ida)->status);
        $this->assertSame('sent', $this->message($idb)->status);
    }

    // ---- inbound ---------------------------------------------------------------------------------------------------------------

    public function test_inbound_stop_opts_the_number_out_and_logs_a_minimal_inbound_message(): void
    {
        $this->settings($this->a);
        $this->sentMessage($this->a, 'wamid.OUT1', '03001234567');

        $this->webhook($this->inboundPayload('923001234567', ' Stop. ', 'wamid.IN-STOP'))->assertOk();

        $digits = '923001234567';
        $this->assertTrue($this->asSystem(fn () => app(OptOuts::class)->isOptedOut($this->a['company']->id, $digits)));
        $in = DB::table('whatsapp_messages')->where('provider_ref', 'wamid.IN-STOP')->first();
        $this->assertSame('in', $in->direction);
        $this->assertSame('received', $in->status);
        $this->assertSame('inbound_stop', $in->purpose);
        $this->assertStringNotContainsString('923001234567', json_encode($in), 'no plain number in the log row');
        $this->assertSame(1, DB::table('audit_logs')->where('company_id', $this->a['company']->id)->where('new_values->action', 'whatsapp_opt_out')->count());
    }

    public function test_stop_then_start_resumes_and_other_text_is_not_a_keyword(): void
    {
        $this->settings($this->a);
        $this->webhook($this->inboundPayload('923001234567', 'please stop calling me', 'wamid.IN-A'))->assertOk();
        $this->assertFalse($this->asSystem(fn () => app(OptOuts::class)->isOptedOut($this->a['company']->id, '923001234567')));

        $this->webhook($this->inboundPayload('923001234567', 'STOP', 'wamid.IN-B'))->assertOk();
        $this->assertTrue($this->asSystem(fn () => app(OptOuts::class)->isOptedOut($this->a['company']->id, '923001234567')));

        $this->webhook($this->inboundPayload('923001234567', 'start', 'wamid.IN-C'))->assertOk();
        $this->assertFalse($this->asSystem(fn () => app(OptOuts::class)->isOptedOut($this->a['company']->id, '923001234567')));
    }

    public function test_urdu_and_replayed_stop_keywords(): void
    {
        $this->settings($this->a);
        $payload = $this->inboundPayload('923001234567', 'بند کریں', 'wamid.IN-UR');
        $this->webhook($payload)->assertOk();
        $this->webhook($payload)->assertOk();

        $this->assertTrue($this->asSystem(fn () => app(OptOuts::class)->isOptedOut($this->a['company']->id, '923001234567')));
        $this->assertSame(1, DB::table('whatsapp_opt_outs')->where('company_id', $this->a['company']->id)->count());
        $this->assertSame(1, DB::table('whatsapp_messages')->where('provider_ref', 'wamid.IN-UR')->count());
    }

    public function test_inbound_log_goes_only_to_the_company_that_wrote_to_that_number(): void
    {
        $this->settings($this->a);
        $this->settings($this->b);
        $this->sentMessage($this->a, 'wamid.OUT-A', '03001234567');

        $this->webhook($this->inboundPayload('923001234567', 'hello', 'wamid.IN-HELLO'))->assertOk();

        $this->assertSame(1, DB::table('whatsapp_messages')->where('provider_ref', 'wamid.IN-HELLO')->where('company_id', $this->a['company']->id)->count());
        $this->assertSame(0, DB::table('whatsapp_messages')->where('provider_ref', 'wamid.IN-HELLO')->where('company_id', $this->b['company']->id)->count());
        // an opt-out, however, protects the patient from every lab on this sender
        $this->webhook($this->inboundPayload('923001234567', 'STOP', 'wamid.IN-STOP2'))->assertOk();
        $this->assertSame(2, DB::table('whatsapp_opt_outs')->count());
    }

    public function test_opt_out_hash_is_per_company(): void
    {
        $this->settings($this->a);
        $this->settings($this->b);
        $this->webhook($this->inboundPayload('923001234567', 'STOP', 'wamid.IN-H'))->assertOk();
        $hashes = DB::table('whatsapp_opt_outs')->pluck('phone_hash')->all();

        $this->assertCount(2, array_unique($hashes));
        $this->assertContains(PhoneNumber::hash($this->a['company']->id, '923001234567'), $hashes);
    }

    public function test_inbound_text_is_stored_encrypted_only(): void
    {
        $this->settings($this->a);
        $this->sentMessage($this->a, 'wamid.OUT-E', '03001234567');
        $this->webhook($this->inboundPayload('923001234567', 'My CNIC is 12345-1234567-1', 'wamid.IN-E'))->assertOk();

        $raw = DB::table('whatsapp_messages')->where('provider_ref', 'wamid.IN-E')->first();
        $this->assertStringNotContainsString('CNIC', (string) $raw->body_encrypted);
        $this->assertSame('My CNIC is 12345-1234567-1', $this->asSystem(fn () => WhatsAppMessage::query()->where('provider_ref', 'wamid.IN-E')->first())->body_encrypted);
    }

    private function reportRowFor(array $lab): string
    {
        Storage::fake(config('lab.phi_disk', 'phi'));

        return $this->finalReport($lab)['report']->id;
    }
}
