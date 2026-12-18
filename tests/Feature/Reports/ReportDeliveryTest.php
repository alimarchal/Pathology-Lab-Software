<?php

namespace Tests\Feature\Reports;

use App\Jobs\Reports\SendReportDeliveryJob;
use App\Mail\ReportReadyMail;
use App\Models\Result\ReportAccessToken;
use App\Models\Result\ReportDelivery;
use App\Services\ReportAccessService;
use App\Services\Reports\Delivery\LogSmsProvider;
use App\Services\Reports\Delivery\Recipient;
use App\Services\Reports\Delivery\ReportDeliveryService;
use App\Services\Reports\Delivery\RetryableDeliveryException;
use App\Services\Reports\Delivery\SmsProvider;
use App\Services\Reports\Delivery\WhatsAppLinkBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** E-mail, SMS stub, WhatsApp (wa.me link + Cloud API with Http::fake only), retries, masking, release gate. */
class ReportDeliveryTest extends TestCase
{
    use BuildsReportFixtures, RefreshDatabase;

    private array $lab;

    private array $x;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        Cache::flush();
        Http::preventStrayRequests(); // no test may reach a real service
        $this->lab = $this->createLab('Delivery Lab');
        $this->x = $this->finalReport($this->lab, patientAttrs: ['phone' => '0300-1234567', 'email' => 'ayesha@example.test']);
        config([
            'reports.whatsapp.token' => 'test-token', 'reports.whatsapp.phone_number_id' => '1234567890', 'reports.whatsapp.template' => 'report_ready',
            'reports.delivery.backoff' => [1, 2, 3], 'reports.delivery.tries' => 3,
        ]);
    }

    private function send(array $body, ?object $user = null)
    {
        return $this->actingAs($user ?? $this->lab['owner'])->postJson(route('reports.deliveries.store', ['labReport' => $this->x['report']->id]), $body);
    }

    /** Run the queued job the way a worker would (the sync driver turns a retryable error into a final failure). Returns true when it asked for a retry. */
    private function work(string $id): bool
    {
        try {
            (new SendReportDeliveryJob($id))->forTenant($this->lab['company']->id)->handle(app(ReportDeliveryService::class), app(ReportAccessService::class));
        } catch (RetryableDeliveryException) {
            return true;
        }

        return false;
    }

    private function delivery(string $id): ReportDelivery
    {
        return $this->asSystem(fn () => ReportDelivery::query()->findOrFail($id));
    }

    public function test_email_with_attachment_is_sent_masked_and_recorded(): void
    {
        Mail::fake();
        $res = $this->send(['channel' => 'email', 'recipient' => 'Ayesha@Example.test', 'mode' => 'attachment'])->assertCreated();
        $id = $res->json('data.id');

        Mail::assertSent(ReportReadyMail::class, function (ReportReadyMail $m) {
            $this->assertTrue($m->hasTo('ayesha@example.test'));
            $this->assertSame('attachment', $m->payload->mode);
            $this->assertCount(1, $m->attachments());
            $this->assertStringStartsWith('%PDF', ($m->payload->pdf)());

            return true;
        });

        $d = $this->delivery($id);
        $this->assertSame('sent', $d->status);
        $this->assertSame(1, $d->attempts);
        $this->assertSame('ayesha@example.test', $d->recipient_encrypted);
        $this->assertStringNotContainsString('ayesha@example.test', (string) $d->recipient);
        $this->assertStringContainsString('@example.test', (string) $d->recipient);

        // the real address never sits in the plain columns / the response / the notification log
        $raw = DB::table('report_deliveries')->where('id', $id)->first();
        $this->assertStringNotContainsString('ayesha', (string) $raw->recipient_encrypted);
        $this->assertStringNotContainsString('ayesha@example.test', json_encode($res->json()));
        $log = DB::table('notification_logs')->where('id', $d->notification_log_id)->first();
        $this->assertSame('email', $log->channel);
        $this->assertSame('sent', $log->status);
        $this->assertStringNotContainsString('ayesha@example.test', json_encode($log));
    }

    public function test_email_link_mode_sends_a_secure_link_and_no_attachment_and_a_pin_once(): void
    {
        Mail::fake();
        $res = $this->send(['channel' => 'email', 'recipient' => 'a@example.test', 'mode' => 'link', 'pin' => true])->assertCreated();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $res->json('pin'));

        Mail::assertSent(ReportReadyMail::class, function (ReportReadyMail $m) use ($res) {
            $this->assertSame([], $m->attachments());
            $this->assertMatchesRegularExpression('#/v/[A-Za-z0-9_-]{22}\.[A-Za-z0-9_-]{24}$#', $m->payload->link);
            $this->assertStringNotContainsString($res->json('pin'), $m->payload->message(), 'the PIN is never sent in the same message');
            $this->assertStringContainsString('PIN', $m->payload->pinHint);

            return true;
        });

        // the PIN is not retrievable afterwards
        $list = $this->actingAs($this->lab['owner'])->getJson(route('reports.deliveries.index', ['labReport' => $this->x['report']->id]))->assertOk();
        $this->assertStringNotContainsString($res->json('pin'), $list->getContent());
        $this->assertNotNull($list->json('data.0.token.id'));
    }

    public function test_the_shared_link_works_with_dob_and_pin_and_can_be_revoked_by_staff(): void
    {
        Mail::fake();
        $res = $this->send(['channel' => 'email', 'recipient' => 'a@example.test', 'mode' => 'link', 'pin' => true])->assertCreated();
        $tokenId = $this->asSystem(fn () => ReportAccessToken::query()->where('delivery_id', $res->json('data.id'))->value('id'));
        $link = null;
        Mail::assertSent(ReportReadyMail::class, function (ReportReadyMail $m) use (&$link) {
            $link = $m->payload->link;

            return true;
        });

        $this->post($link, ['dob' => '1990-05-17', 'pin' => $res->json('pin')])->assertRedirect();
        $this->get($link.'/pdf')->assertOk();

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->lab['owner'])->deleteJson(route('reports.tokens.revoke', ['reportToken' => $tokenId]))->assertOk();
        $this->flushSession();
        $this->post($link, ['dob' => '1990-05-17', 'pin' => $res->json('pin')]);
        $this->get($link.'/pdf')->assertNotFound();
    }

    public function test_whatsapp_click_to_send_builds_a_wa_me_link_with_the_secure_link_and_pin_hint(): void
    {
        $res = $this->send(['channel' => 'whatsapp', 'via' => 'link', 'pin' => true])->assertCreated();
        $url = $res->json('wa_url');

        $this->assertStringStartsWith('https://wa.me/923001234567?text=', $url);
        $text = urldecode(substr($url, strlen('https://wa.me/923001234567?text=')));
        $this->assertMatchesRegularExpression('#https?://[^ ]+/v/[A-Za-z0-9_-]{22}\.[A-Za-z0-9_-]{24}#', $text);
        $this->assertStringContainsString('PIN', $text);
        $this->assertStringContainsString($this->x['report']->report_no, $text);
        $this->assertStringNotContainsString('Ayesha', $text);
        $this->assertStringNotContainsString($res->json('pin'), $text);

        $d = $this->delivery($res->json('data.id'));
        $this->assertSame('wa_link', $d->mode);
        $this->assertSame('sent', $d->status);
        Http::assertNothingSent();
    }

    public function test_whatsapp_cloud_api_request_shape_and_success(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.HBgL123']]], 200)]);
        $res = $this->send(['channel' => 'whatsapp', 'via' => 'api'])->assertCreated();

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $b = $request->data();
            $this->assertSame('https://graph.facebook.com/v22.0/1234567890/messages', $request->url());
            $this->assertSame('Bearer test-token', $request->header('Authorization')[0]);
            $this->assertSame('whatsapp', $b['messaging_product']);
            $this->assertSame('923001234567', $b['to']);
            $this->assertSame('template', $b['type']);
            $this->assertSame('report_ready', $b['template']['name']);
            $this->assertSame('en', $b['template']['language']['code']);
            $this->assertSame('body', $b['template']['components'][0]['type']);
            $this->assertCount(3, $b['template']['components'][0]['parameters']);
            $this->assertStringContainsString('/v/', json_encode($b, JSON_UNESCAPED_SLASHES));
            $this->assertStringNotContainsString('Ayesha', json_encode($b));

            return true;
        });

        $d = $this->delivery($res->json('data.id'));
        $this->assertSame('sent', $d->status);
        $this->assertSame('wamid.HBgL123', $d->provider_ref);
    }

    public function test_whatsapp_cloud_temporary_failure_is_retried_with_backoff_then_succeeds(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'Too many messages', 'type' => 'OAuthException', 'code' => 130429]], 429)
            ->push(['messages' => [['id' => 'wamid.OK']]], 200)]);
        Queue::fake();
        $res = $this->send(['channel' => 'whatsapp', 'via' => 'api'])->assertCreated();
        $id = $res->json('data.id');
        Queue::assertPushed(SendReportDeliveryJob::class, fn ($j) => $j->deliveryId === $id && $j->tenantCompanyId === $this->lab['company']->id);
        $this->assertTrue($this->work($id), 'a 429 asks the worker to retry');

        $d = $this->delivery($id);
        $this->assertSame('queued', $d->status, 'waiting for the retry');
        $this->assertSame(1, $d->attempts);
        $this->assertNotNull($d->next_retry_at);
        $this->assertStringContainsString('temporary error 130429', (string) $d->last_error);

        // the worker comes back later and the provider recovered
        $this->assertFalse($this->work($id));

        $d = $this->delivery($id);
        $this->assertSame('sent', $d->status);
        $this->assertSame(2, $d->attempts);
        $this->assertNull($d->next_retry_at);
        $this->assertNull($d->last_error);
        $this->assertSame([1, 2, 3], (new SendReportDeliveryJob($id))->backoff());
        $this->assertSame(3, (new SendReportDeliveryJob($id))->tries);
    }

    public function test_permanent_whatsapp_failure_is_not_retried_and_can_be_retried_by_staff(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'Recipient phone number not in allowed list', 'type' => 'OAuthException', 'code' => 131030]], 400)
            ->push(['messages' => [['id' => 'wamid.LATER']]], 200)]);
        $res = $this->send(['channel' => 'whatsapp', 'via' => 'api'])->assertCreated();
        $id = $res->json('data.id');

        Http::assertSentCount(1);
        $d = $this->delivery($id);
        $this->assertSame('failed', $d->status);
        $this->assertStringContainsString('not in allowed list', (string) $d->last_error);
        $this->assertNull($d->next_retry_at);
        $this->assertSame('failed', DB::table('notification_logs')->where('id', $d->notification_log_id)->value('status'));

        $this->actingAs($this->lab['owner'])->postJson(route('reports.deliveries.retry', ['reportDelivery' => $id]))->assertOk();
        $this->assertSame('', (string) $this->delivery($id)->last_error);
        $this->assertSame('sent', $this->delivery($id)->status);
        $this->assertSame(2, $this->delivery($id)->attempts);

        // a sent delivery cannot be "retried"
        $this->actingAs($this->lab['owner'])->postJson(route('reports.deliveries.retry', ['reportDelivery' => $id]))->assertStatus(422);
    }

    public function test_unconfigured_cloud_api_fails_cleanly_without_calling_anything(): void
    {
        config(['reports.whatsapp.token' => null]);
        $res = $this->send(['channel' => 'whatsapp', 'via' => 'api'])->assertCreated();
        $this->assertSame('failed', $this->delivery($res->json('data.id'))->status);
        Http::assertNothingSent();
    }

    public function test_connection_errors_are_retryable_and_the_final_failure_is_recorded(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timeout'));
        Queue::fake();
        $res = $this->send(['channel' => 'whatsapp', 'via' => 'api'])->assertCreated();
        $id = $res->json('data.id');
        $this->assertTrue($this->work($id));
        $this->assertSame('queued', $this->delivery($id)->status);

        // retries are used up: the queue calls failed()
        $job = (new SendReportDeliveryJob($id))->forTenant($this->lab['company']->id);
        $job->failed(new \RuntimeException('exhausted'));
        $d = $this->delivery($id);
        $this->assertSame('failed', $d->status);
        $this->assertNull($d->next_retry_at);
    }

    public function test_sms_goes_through_the_provider_interface_and_the_stub_is_the_default(): void
    {
        $this->app->bind(FakeSms::class, fn () => new FakeSms);
        config(['reports.sms.provider_class' => FakeSms::class]);
        $res = $this->send(['channel' => 'sms', 'recipient' => '0300 1234567'])->assertCreated();

        $this->assertSame('sent', $this->delivery($res->json('data.id'))->status);
        $this->assertSame('923001234567', FakeSms::$last[0]);
        $this->assertStringContainsString('/v/', FakeSms::$last[1]);
        $this->assertStringNotContainsString('Ayesha', FakeSms::$last[1]);

        // default stub
        config(['reports.sms.provider_class' => LogSmsProvider::class]);
        Log::spy();
        $res = $this->send(['channel' => 'sms'])->assertCreated();
        $this->assertSame('sent', $this->delivery($res->json('data.id'))->status);
    }

    public function test_print_and_portal_are_recorded_without_a_recipient(): void
    {
        $this->send(['channel' => 'print'])->assertCreated()->assertJsonPath('data.status', 'delivered');
        $this->asSystem(fn () => DB::table('patient_portal_accounts')->delete()); // finalising auto-issues a login; this case is the patient without one
        $this->send(['channel' => 'portal'])->assertStatus(422); // no portal login yet
        $this->assertSame(1, DB::table('report_deliveries')->where('report_id', $this->x['report']->id)->count());
    }

    public function test_invalid_recipients_and_channels_are_rejected(): void
    {
        Mail::fake();
        $this->send(['channel' => 'email', 'recipient' => 'not-an-email'])->assertStatus(422);
        $this->send(['channel' => 'sms', 'recipient' => 'abc'])->assertStatus(422);
        $this->send(['channel' => 'telegram'])->assertStatus(422);
        $this->send(['channel' => 'sms', 'mode' => 'attachment'])->assertStatus(422);
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('report_deliveries')->count());
    }

    public function test_an_unpaid_report_cannot_be_sent_but_can_after_release(): void
    {
        Mail::fake();
        $held = $this->finalReport($this->lab, unpaid: true, patientAttrs: ['email' => 'h@example.test']);
        $url = route('reports.deliveries.store', ['labReport' => $held['report']->id]);

        $this->actingAs($this->lab['owner'])->postJson($url, ['channel' => 'email', 'recipient' => 'h@example.test', 'mode' => 'link'])
            ->assertStatus(409)->assertJsonPath('code', 'report_held_unpaid');
        Mail::assertNothingSent();

        $this->actingAs($this->lab['owner'])->postJson(route('reports.release', ['labReport' => $held['report']->id]), ['reason' => 'Approved by manager'])->assertOk();
        $this->actingAs($this->lab['owner'])->postJson($url, ['channel' => 'email', 'recipient' => 'h@example.test', 'mode' => 'link'])->assertCreated();
        Mail::assertSentCount(1);
    }

    public function test_recipient_helpers_normalise_and_mask(): void
    {
        $this->assertSame('923001234567', Recipient::phone('0300-1234567'));
        $this->assertSame('923001234567', Recipient::phone('+92 300 1234567'));
        $this->assertSame('14155550123', Recipient::phone('+1 (415) 555-0123'));
        $this->assertSame('a@b.test', Recipient::email(' A@B.test '));
        $this->assertStringNotContainsString('1234567', Recipient::mask('whatsapp', '923001234567'));
        $this->assertStringEndsWith('67', Recipient::mask('sms', '923001234567'));
        $this->assertStringNotContainsString('ayesha', Recipient::mask('email', 'ayesha@example.test'));
        $this->assertStringStartsWith('https://wa.me/923001234567?text=', app(WhatsAppLinkBuilder::class)->url('0300-1234567', 'hello world'));
    }

    public function test_a_revoked_link_stops_a_queued_delivery(): void
    {
        Mail::fake();
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'down', 'code' => 2]], 500)]);
        Queue::fake();
        $res = $this->send(['channel' => 'whatsapp', 'via' => 'api'])->assertCreated();
        $id = $res->json('data.id');
        $this->asSystem(fn () => ReportAccessToken::query()->where('delivery_id', $id)->update(['revoked_at' => now(), 'revoked_by' => $this->lab['owner']->id]));

        $this->work($id);
        $this->assertSame('failed', $this->delivery($id)->status);
    }
}

class FakeSms implements SmsProvider
{
    /** @var array{0: string, 1: string}|null */
    public static ?array $last = null;

    public function send(string $to, string $text): ?string
    {
        self::$last = [$to, $text];

        return 'fake-1';
    }
}
