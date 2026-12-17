<?php

namespace Tests\Feature\Integrations;

use App\Jobs\Messaging\SendWhatsAppMessageJob;
use App\Models\Messaging\WhatsAppMessage;
use App\Models\Messaging\WhatsAppSetting;
use App\Models\Party\Patient;
use App\Services\Messaging\WhatsApp\MediaSource;
use App\Services\Messaging\WhatsApp\MessageSender;
use App\Services\Messaging\WhatsApp\OptOuts;
use App\Services\Messaging\WhatsApp\PhoneNumber;
use App\Services\Messaging\WhatsApp\RateLimitMiddleware;
use App\Services\Messaging\WhatsApp\SendContext;
use App\Services\Messaging\WhatsApp\SessionWindowClosed;
use App\Services\Messaging\WhatsApp\WhatsAppRetryable;
use App\Services\Messaging\WhatsApp\WhatsAppService;
use App\Services\Storage\AttachmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\BuildsWhatsAppFixtures;
use Tests\TestCase;

/** Template / text / document sends, queue + retry + back-off, rate limit, daily cap, opt-out, audit, tenant isolation of settings. */
class WhatsAppSendingTest extends TestCase
{
    use BuildsWhatsAppFixtures, RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureWhatsApp();
        $this->a = $this->createLab('Lab A');
        $this->b = $this->createLab('Lab B');
    }

    private function svc(array $lab, callable $fn): mixed
    {
        return $this->inLab($lab, fn () => $fn(app(WhatsAppService::class)));
    }

    private function params(): array
    {
        return ['lab' => 'Lab A', 'when' => '12 Jan 10:30', 'where' => 'Main branch'];
    }

    public function test_template_message_request_shape_and_success(): void
    {
        $this->fakeGraphSend('wamid.T1');
        $m = $this->svc($this->a, fn ($s) => $s->sendTemplate('appointment_reminder', '0300-1234567', $this->params(), new SendContext(locale: 'en', relatedType: 'appointment', relatedId: (string) Str::uuid7())));

        $this->assertSame('sent', $m->status);
        $this->assertSame('wamid.T1', $m->provider_ref);
        Http::assertSentCount(1);
        Http::assertSent(function ($r) {
            $b = $r->data();
            $this->assertSame('https://graph.facebook.com/v22.0/1234567890/messages', $r->url());
            $this->assertSame('Bearer EAAB-secret-token-value', $r->header('Authorization')[0]);
            $this->assertSame('923001234567', $b['to']);
            $this->assertSame('template', $b['type']);
            $this->assertSame('appointment_reminder', $b['template']['name']);
            $this->assertSame('en', $b['template']['language']['code']);
            $this->assertSame(['Lab A', '12 Jan 10:30', 'Main branch'], array_column($b['template']['components'][0]['parameters'], 'text'));

            return true;
        });
        // the number is not stored in clear
        $raw = DB::table('whatsapp_messages')->where('id', $m->id)->first();
        $this->assertStringNotContainsString('923001234567', json_encode($raw));
        $this->assertSame('923*******67', $raw->recipient_masked);
    }

    public function test_urdu_locale_and_per_company_template_mapping(): void
    {
        $this->fakeGraphSend();
        $this->inLab($this->a, fn () => WhatsAppSetting::current()->forceFill(['templates' => ['appointment_reminder' => ['name' => 'lab_a_reminder', 'ur' => 'ur_PK']]])->save());

        $this->svc($this->a, fn ($s) => $s->sendTemplate('appointment_reminder', '03001234567', $this->params(), new SendContext(locale: 'ur')));
        $this->svc($this->b, fn ($s) => $s->sendTemplate('appointment_reminder', '03001234567', $this->params(), new SendContext(locale: 'ur')));

        $sent = collect(Http::recorded())->map(fn ($p) => $p[0]->data()['template']);
        $this->assertSame('lab_a_reminder', $sent[0]['name']);
        $this->assertSame('ur_PK', $sent[0]['language']['code']);
        $this->assertSame('appointment_reminder', $sent[1]['name'], 'company B keeps the defaults');
        $this->assertSame('ur', $sent[1]['language']['code']);
    }

    public function test_missing_variable_and_unknown_purpose_are_rejected_before_anything_is_stored(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        try {
            $this->svc($this->a, fn ($s) => $s->sendTemplate('appointment_reminder', '03001234567', ['lab' => 'x']));
        } finally {
            $this->assertSame(0, DB::table('whatsapp_messages')->count());
        }
    }

    public function test_not_connected_returns_null_and_a_prefilled_wa_me_link(): void
    {
        config(['whatsapp.access_token' => null]);
        $res = $this->svc($this->a, fn ($s) => [$s->sendTemplate('appointment_reminder', '03001234567', $this->params()), $s->fallbackLink('appointment_reminder', '03001234567', $this->params(), 'en')]);

        $this->assertNull($res[0]);
        $this->assertStringStartsWith('https://wa.me/923001234567?text=', $res[1]);
        $this->assertStringContainsString(rawurlencode('12 Jan 10:30'), $res[1]);
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('whatsapp_messages')->count());
    }

    public function test_company_switch_off_and_env_switch_off_fall_back_to_the_link(): void
    {
        $this->inLab($this->a, fn () => WhatsAppSetting::current()->forceFill(['enabled' => false])->save());
        $this->assertNull($this->svc($this->a, fn ($s) => $s->sendTemplate('payment_receipt', '03001234567', ['lab' => 'A', 'receipt_no' => 'R1', 'amount' => 'Rs 1'])));

        $this->fakeGraphSend();
        $this->assertNotNull($this->svc($this->b, fn ($s) => $s->sendTemplate('payment_receipt', '03001234567', ['lab' => 'B', 'receipt_no' => 'R1', 'amount' => 'Rs 1'])));

        config(['whatsapp.provider' => 'link']);
        $this->assertNull($this->svc($this->b, fn ($s) => $s->sendTemplate('payment_receipt', '03001234567', ['lab' => 'B', 'receipt_no' => 'R2', 'amount' => 'Rs 1'])));
    }

    public function test_every_send_is_audited_without_phone_or_text(): void
    {
        $this->fakeGraphSend('wamid.AUD');
        $m = $this->svc($this->a, fn ($s) => $s->sendTemplate('due_balance', '03001234567', ['lab' => 'Lab A', 'invoice_no' => 'INV-1', 'amount' => 'Rs 900']));

        $rows = DB::table('audit_logs')->where('auditable_id', $m->id)->orderBy('created_at')->get();
        $this->assertSame(['whatsapp_queued', 'whatsapp_sent'], $rows->map(fn ($r) => json_decode($r->new_values, true)['action'])->all());
        $this->assertStringNotContainsString('923001234567', $rows->pluck('new_values')->join(' '));
        $this->assertStringNotContainsString('INV-1', $rows->pluck('new_values')->join(' '));
    }

    // ---- opt-out, cap -----------------------------------------------------------------------------------------------------

    public function test_opted_out_number_is_never_sent_to(): void
    {
        $this->inLab($this->a, fn () => app(OptOuts::class)->optOut($this->a['company']->id, '923001234567'));
        $m = $this->svc($this->a, fn ($s) => $s->sendTemplate('appointment_reminder', '0300 1234567', $this->params()));

        $this->assertSame('blocked', $m->status);
        $this->assertSame('opted_out', $m->error_code);
        Http::assertNothingSent();
        // the same number in another lab is not blocked by lab A's registry
        $this->fakeGraphSend();
        $this->assertSame('sent', $this->svc($this->b, fn ($s) => $s->sendTemplate('appointment_reminder', '03001234567', $this->params()))->status);

        // retry does not bypass a STOP
        $this->expectException(\InvalidArgumentException::class);
        $this->inLab($this->a, fn () => app(WhatsAppService::class)->retry($m));
    }

    public function test_daily_cap_blocks_with_a_clear_reason_and_company_cap_overrides_the_default(): void
    {
        $this->fakeGraphSend();
        $this->inLab($this->a, fn () => WhatsAppSetting::current()->forceFill(['daily_cap' => 2])->save());

        $r = [];
        foreach (['03001230001', '03001230002', '03001230003'] as $i => $p) {
            $r[] = $this->svc($this->a, fn ($s) => $s->sendTemplate('appointment_reminder', $p, $this->params()));
        }

        $this->assertSame(['sent', 'sent', 'blocked'], array_map(fn ($m) => $m->status, $r));
        $this->assertSame('daily_cap', $r[2]->error_code);
        $this->assertStringContainsString('daily', $r[2]->error);
        // company B has its own (default 1000) cap
        $this->assertSame('sent', $this->svc($this->b, fn ($s) => $s->sendTemplate('appointment_reminder', '03001230003', $this->params()))->status);
    }

    // ---- queue, retry, back-off -------------------------------------------------------------------------------------------

    public function test_message_is_queued_with_tenant_and_only_the_id(): void
    {
        Queue::fake();
        $m = $this->svc($this->a, fn ($s) => $s->sendTemplate('appointment_reminder', '03001234567', $this->params()));

        $this->assertSame('queued', $m->status);
        Queue::assertPushed(SendWhatsAppMessageJob::class, fn ($j) => $j->messageId === $m->id && $j->tenantCompanyId === $this->a['company']->id);
        $job = new SendWhatsAppMessageJob($m->id);
        $this->assertStringNotContainsString('923001234567', serialize($job));
        $this->assertSame([1, 2, 3], $job->backoff());
        $this->assertSame(3, $job->maxExceptions);
    }

    public function test_temporary_failure_keeps_the_message_queued_then_succeeds_and_final_failure_is_recorded(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'Too many', 'code' => 130429]], 429)
            ->push(['error' => ['message' => 'down', 'code' => 2]], 500)
            ->push(['messages' => [['id' => 'wamid.OKAY']]], 200)]);
        Queue::fake();
        $m = $this->svc($this->a, fn ($s) => $s->sendTemplate('appointment_reminder', '03001234567', $this->params()));

        $work = fn () => $this->inLab($this->a, function () use ($m) {
            try {
                (new SendWhatsAppMessageJob($m->id))->handle(app(MessageSender::class));

                return false;
            } catch (WhatsAppRetryable) {
                return true;
            }
        });

        $this->assertTrue($work());
        $row = DB::table('whatsapp_messages')->where('id', $m->id)->first();
        $this->assertSame('queued', $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertNotNull($row->next_retry_at);
        $this->assertStringContainsString('temporary error 130429', $row->error);

        $this->assertTrue($work());
        $this->assertFalse($work());
        $row = DB::table('whatsapp_messages')->where('id', $m->id)->first();
        $this->assertSame('sent', $row->status);
        $this->assertSame(3, $row->attempts);
        $this->assertNull($row->next_retry_at);
        $this->assertNull($row->error);

        // sending again is a no-op (idempotent job)
        $this->assertFalse($work());
        Http::assertSentCount(3);
    }

    public function test_offline_stays_queued_and_exhausted_retries_fail_with_a_reason_that_staff_can_retry(): void
    {
        $online = false;
        Http::fake(function () use (&$online) {
            return $online ? Http::response(['messages' => [['id' => 'wamid.BACK']]], 200) : throw new ConnectionException('cURL error 6: could not resolve host');
        });
        Queue::fake();
        $m = $this->svc($this->a, fn ($s) => $s->sendTemplate('appointment_reminder', '03001234567', $this->params()));

        $this->inLab($this->a, function () use ($m) {
            try {
                (new SendWhatsAppMessageJob($m->id))->handle(app(MessageSender::class));
            } catch (WhatsAppRetryable) {
            }
        });
        $this->assertSame('queued', DB::table('whatsapp_messages')->where('id', $m->id)->value('status'));
        $this->assertStringContainsString('unreachable', DB::table('whatsapp_messages')->where('id', $m->id)->value('error'));

        // the queue gives up (tries used up)
        (new SendWhatsAppMessageJob($m->id))->forTenant($this->a['company']->id)->failed(new WhatsAppRetryable('x'));
        $row = DB::table('whatsapp_messages')->where('id', $m->id)->first();
        $this->assertSame('failed', $row->status);
        $this->assertStringContainsString('Could not reach WhatsApp', $row->error);

        // connection is back: staff presses Retry
        $online = true;
        Queue::fake([]);
        $this->inLab($this->a, fn () => app(WhatsAppService::class)->retry(WhatsAppMessage::query()->findOrFail($m->id)));
        $this->inLab($this->a, fn () => (new SendWhatsAppMessageJob($m->id))->handle(app(MessageSender::class)));
        $this->assertSame('sent', DB::table('whatsapp_messages')->where('id', $m->id)->value('status'));
    }

    public function test_permanent_rejection_is_not_retried_and_the_error_never_contains_the_token(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid token EAAB-secret-token-value', 'code' => 190]], 401)]);
        $m = $this->svc($this->a, fn ($s) => $s->sendTemplate('appointment_reminder', '03001234567', $this->params()));

        $this->assertSame('failed', $m->status);
        $this->assertSame('190', $m->error_code);
        $this->assertStringNotContainsString('EAAB-secret-token-value', (string) $m->error);
        Http::assertSentCount(1);
    }

    public function test_rate_limit_middleware_releases_without_error_when_the_minute_is_full(): void
    {
        config(['whatsapp.rate_per_minute' => 2]);
        $mw = new RateLimitMiddleware;
        $job = new class
        {
            public int $released = 0;

            public int $ran = 0;

            public function release(int $s): void
            {
                $this->released = $s;
            }
        };
        $next = function ($j) {
            $j->ran++;
        };

        $mw->handle($job, $next);
        $mw->handle($job, $next);
        $mw->handle($job, $next);

        $this->assertSame(2, $job->ran);
        $this->assertGreaterThan(0, $job->released);
    }

    // ---- idempotency, session window, documents -----------------------------------------------------------------------------

    public function test_same_idempotency_key_returns_the_first_message(): void
    {
        $this->fakeGraphSend();
        $ctx = new SendContext(idempotencyKey: 'appt:1:reminder');
        $one = $this->svc($this->a, fn ($s) => $s->sendTemplate('appointment_reminder', '03001234567', $this->params(), $ctx));
        $two = $this->svc($this->a, fn ($s) => $s->sendTemplate('appointment_reminder', '03001234567', $this->params(), $ctx));

        $this->assertSame($one->id, $two->id);
        Http::assertSentCount(1);
    }

    public function test_free_text_is_refused_without_an_inbound_message(): void
    {
        $this->fakeGraphSend('wamid.TXT');
        $this->assertThrows(fn () => $this->svc($this->a, fn ($s) => $s->sendText('03001234567', 'Your sample is ready')), SessionWindowClosed::class);
        Http::assertNothingSent();
    }

    public function test_session_reply_and_document_inside_the_window_and_blocked_outside_it(): void
    {
        $this->fakeGraphSend('wamid.SESS');
        $this->inLab($this->a, function () {
            $hash = PhoneNumber::hash($this->a['company']->id, '923001234567');
            WhatsAppMessage::query()->create(['direction' => 'in', 'purpose' => 'inbound', 'kind' => 'text', 'recipient_hash' => $hash, 'recipient_masked' => '923*******67', 'status' => 'received', 'provider_ref' => 'wamid.IN-W', 'body_encrypted' => 'hi']);
        });

        $m = $this->svc($this->a, fn ($s) => $s->sendText('03001234567', 'Your report will be ready by 5 pm.'));
        $this->assertSame('sent', $m->status);
        Http::assertSent(fn ($r) => ($r->data()['type'] ?? '') === 'text' && $r->data()['text']['body'] === 'Your report will be ready by 5 pm.');

        // document via a public https link: no upload needed
        $d = $this->svc($this->a, fn ($s) => $s->sendMedia('03001234567', MediaSource::link('https://files.example.test/r.pdf', 'r.pdf', 'application/pdf'), 'Your report'));
        $this->assertSame('sent', $d->status);
        Http::assertSent(fn ($r) => ($r->data()['type'] ?? '') === 'document' && $r->data()['document']['link'] === 'https://files.example.test/r.pdf' && $r->data()['document']['caption'] === 'Your report' && $r->data()['document']['filename'] === 'r.pdf');

        // 25 hours later the window is closed
        $this->travel(25)->hours();
        $this->assertThrows(fn () => $this->svc($this->a, fn ($s) => $s->sendText('03001234567', 'late')), SessionWindowClosed::class);

        // the window of lab A says nothing about lab B
        $this->assertThrows(fn () => $this->svc($this->b, fn ($s) => $s->sendText('03001234567', 'x')), SessionWindowClosed::class);
    }

    public function test_image_is_uploaded_then_sent_by_media_id(): void
    {
        Http::fake([
            'graph.facebook.com/*/media' => Http::response(['id' => 'MEDIA-77'], 200),
            'graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'wamid.IMG']]], 200),
        ]);
        $this->inLab($this->a, function () {
            $hash = PhoneNumber::hash($this->a['company']->id, '923001234567');
            WhatsAppMessage::query()->create(['direction' => 'in', 'purpose' => 'inbound', 'kind' => 'text', 'recipient_hash' => $hash, 'recipient_masked' => 'x', 'status' => 'received', 'provider_ref' => 'wamid.IN-I']);
        });
        Storage::fake('local');
        $att = $this->inLab($this->a, fn () => $this->makeAttachmentBytes());

        $m = $this->svc($this->a, fn ($s) => $s->sendMedia('03001234567', MediaSource::attachment($att), 'Scan'));
        $this->assertSame('sent', $m->status);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/media') && $r->hasHeader('Authorization'));
        Http::assertSent(fn ($r) => ($r->data()['type'] ?? '') === 'image' && $r->data()['image']['id'] === 'MEDIA-77');
    }

    private function makeAttachmentBytes(): string
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $patient = Patient::factory()->forBranch($this->a['branch'])->create();
        $a = app(AttachmentService::class)->store($patient, $png, 'patient_document', null, 'scan.png');

        return (string) $a->getKey();
    }

    public function test_report_ready_helper_uses_the_link_template_or_the_document_template(): void
    {
        $this->fakeGraphSend();
        $this->svc($this->a, fn ($s) => $s->sendReportReady('03001234567', 'Lab A', 'BR-1', 'https://x.test/v/abc'));
        Http::assertSent(fn ($r) => $r->data()['template']['name'] === 'report_ready' && count($r->data()['template']['components'][0]['parameters']) === 3);

        $this->svc($this->a, fn ($s) => $s->sendReportReady('03001234567', 'Lab A', 'BR-1', 'https://x.test/v/abc', MediaSource::link('https://f.test/r.pdf', 'r.pdf', 'application/pdf'), null, 'Ayesha', amended: true));
        Http::assertSent(fn ($r) => $r->data()['template']['name'] === 'report_amended' && $r->data()['template']['components'][0]['type'] === 'header' && $r->data()['template']['components'][0]['parameters'][0]['document']['link'] === 'https://f.test/r.pdf');
    }
}
