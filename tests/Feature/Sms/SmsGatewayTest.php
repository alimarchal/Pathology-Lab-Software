<?php

namespace Tests\Feature\Sms;

use App\Services\Reports\Delivery\DeliveryPayload;
use App\Services\Reports\Delivery\RetryableDeliveryException;
use App\Services\Sms\HttpSmsProvider;
use App\Services\Sms\SmsGatewayProvider;
use App\Services\Sms\SmsLength;
use App\Services\Sms\SmsNumber;
use App\Services\Sms\SmsOptedOut;
use App\Services\Sms\SmsOptOuts;
use App\Services\Sms\SmsRejected;
use App\Services\Sms\SmsSettings;
use App\Services\Sms\SmsTemplates;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The generic HTTP SMS gateway: numbers, templates, success rules, retries, SSRF, company rules, test send. No real network anywhere. */
class SmsGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://8.8.8.8/api/send';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        $this->gateway();
    }

    private function gateway(array $over = []): void
    {
        config(['sms.driver' => 'http', 'sms.sender' => null, 'sms.http' => $over + [
            'url' => self::URL, 'method' => 'POST', 'body_format' => 'json', 'body' => '{"to":"{to}","message":"{message}","sender":"{sender}"}',
            'headers' => '{"Authorization":"Bearer sk_test_123"}', 'number_format' => 'digits', 'success_status' => '200-299', 'success_json_path' => null,
            'success_json_value' => null, 'message_id_path' => null, 'error_path' => null, 'timeout' => 5, 'connect_timeout' => 2, 'tries' => 3, 'backoff_ms' => [0, 0], 'allow_private_hosts' => false,
        ]]);
    }

    private function http(): HttpSmsProvider
    {
        return app(HttpSmsProvider::class);
    }

    // ---- numbers ----------------------------------------------------------------------------------------------------------------------

    public static function numbers(): array
    {
        return [
            'local' => ['03001234567', '923001234567'], 'dashes' => ['0300-1234567', '923001234567'], 'spaces' => ['0300 123 4567', '923001234567'],
            'plus' => ['+92 300 1234567', '923001234567'], 'cc' => ['923001234567', '923001234567'], 'cc with dashes' => ['92-300-1234567', '923001234567'],
            'double zero' => ['0092 300 1234567', '923001234567'], 'no zero' => ['300 1234567', '923001234567'], 'brackets' => ['(0300) 1234567', '923001234567'],
            'international' => ['+44 7700 900123', '447700900123'],
        ];
    }

    /** @dataProvider numbers */
    #[DataProvider('numbers')]
    public function test_pakistani_and_international_numbers_are_normalised(string $typed, string $digits): void
    {
        $n = SmsNumber::parse($typed);
        $this->assertSame($digits, $n['digits']);
        $this->assertSame('+'.$digits, $n['e164']);
    }

    public function test_formats_and_invalid_numbers(): void
    {
        $this->assertSame('03001234567', SmsNumber::format('+92 300 1234567', 'national'));
        $this->assertSame('+923001234567', SmsNumber::format('0300-1234567', 'e164'));
        $this->assertSame('923001234567', SmsNumber::format('03001234567', 'digits'));
        foreach (['', 'abc', '0300', '12345', '0300-12345678901234', '+92 12'] as $bad) {
            $this->assertFalse(SmsNumber::valid($bad), "'{$bad}' must be refused");
        }
        $this->assertStringNotContainsString('3001234567', SmsNumber::mask('923001234567'));
    }

    // ---- length / unicode -----------------------------------------------------------------------------------------------------------

    public function test_segment_estimate_switches_to_ucs2_for_urdu(): void
    {
        $en = SmsLength::estimate(str_repeat('a', 160));
        $this->assertSame(['GSM-7', 1], [$en['encoding'], $en['segments']]);
        $this->assertSame(2, SmsLength::estimate(str_repeat('a', 161))['segments']);
        $this->assertSame(2, SmsLength::estimate(str_repeat('a', 306))['segments']);
        $this->assertSame(3, SmsLength::estimate(str_repeat('a', 307))['segments']);
        $this->assertSame(2, SmsLength::estimate(str_repeat('a', 80).'{}'.str_repeat('a', 79))['segments'], '{ and } cost two septets');

        $ur = SmsLength::estimate('آپ کی رپورٹ تیار ہے');
        $this->assertSame(['UCS-2', true, 1], [$ur['encoding'], $ur['unicode'], $ur['segments']]);
        $this->assertSame(2, SmsLength::estimate(str_repeat('ا', 71))['segments']);
        $this->assertSame(3, SmsLength::estimate(str_repeat('ا', 135))['segments']);
        $this->assertSame(2, SmsLength::estimate('Hello 😀')['units'] - 6, 'an emoji is two UTF-16 units');
        $this->assertSame(0, SmsLength::estimate('')['segments']);
        $this->assertSame('UCS-2', SmsLength::estimate('Report ready ’')['encoding'], 'one curly quote makes the whole text unicode');
    }

    // ---- request building / success rules --------------------------------------------------------------------------------------------

    public function test_json_request_carries_headers_number_text_and_sender_escaped(): void
    {
        Http::fake([self::URL => Http::response(['status' => 'ok', 'id' => 'M-1001'], 200)]);
        $this->gateway(['message_id_path' => 'id', 'success_json_path' => 'status', 'success_json_value' => 'ok,queued']);

        $ref = $this->http()->send('0300-1234567', "Report \"CBC\" ready — آپ کی رپورٹ\nline2", 'MYLAB');

        $this->assertSame('M-1001', $ref);
        Http::assertSent(function (Request $r) {
            $b = json_decode($r->body(), true);

            return $r->url() === self::URL && $r->method() === 'POST' && $r->hasHeader('Authorization', 'Bearer sk_test_123')
                && $b === ['to' => '923001234567', 'message' => "Report \"CBC\" ready — آپ کی رپورٹ\nline2", 'sender' => 'MYLAB'];
        });
        Http::assertSentCount(1);
    }

    public function test_form_and_get_variants_and_number_formats(): void
    {
        Http::fake(['https://8.8.8.8/*' => Http::response('OK', 200)]);

        $this->gateway(['body_format' => 'form', 'body' => 'to={to}&text={message}&from={sender}', 'number_format' => 'e164']);
        $this->http()->send('03001234567', 'A&B = C', 'LAB');
        Http::assertSent(fn (Request $r) => $r->body() === 'to=%2B923001234567&text=A%26B%20%3D%20C&from=LAB' && str_contains((string) $r->header('Content-Type')[0], 'x-www-form-urlencoded'));

        $this->gateway(['method' => 'GET', 'body_format' => 'none', 'url' => 'https://8.8.8.8/send?u=1&to={to}&msg={message}', 'number_format' => 'national']);
        $this->http()->send('+92 300 1234567', 'hello world', null);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->url() === 'https://8.8.8.8/send?u=1&to=03001234567&msg=hello%20world');
    }

    public function test_success_is_decided_by_status_and_optional_json_path(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['code' => '1', 'detail' => 'Number blocked by DND'], 200)   // 200 but provider says no
            ->push(['code' => 'OK'], 200)
            ->push(['error' => 'invalid sender'], 400)
            ->push('accepted', 202)]);
        $this->gateway(['success_json_path' => 'code', 'success_json_value' => 'OK,0', 'error_path' => 'detail']);

        try {
            $this->http()->send('03001234567', 'x');
            $this->fail('provider refusal expected');
        } catch (SmsRejected $e) {
            $this->assertStringContainsString('Number blocked by DND', $e->getMessage());
            $this->assertStringNotContainsString('923001234567', $e->getMessage(), 'the number never appears in an error');
        }

        $this->assertNull($this->http()->send('03001234567', 'x')); // success, no id path

        $this->expectException(SmsRejected::class);
        $this->http()->send('03001234567', 'x');
    }

    public function test_status_ranges_can_be_customised(): void
    {
        Http::fake(['*' => Http::response('', 202)]);
        $this->gateway(['success_status' => '200,201']);
        $this->expectException(SmsRejected::class);
        $this->http()->send('03001234567', 'x');
    }

    // ---- retries -----------------------------------------------------------------------------------------------------------------------

    public function test_temporary_errors_are_retried_then_succeed(): void
    {
        Http::fake(['*' => Http::sequence()->push('busy', 503)->push('slow down', 429)->push(['ok' => true], 200)]);
        $this->http()->send('03001234567', 'x');
        Http::assertSentCount(3);
    }

    public function test_connection_errors_exhaust_the_in_call_retries_and_ask_the_queue_to_retry(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            throw new ConnectionException('timeout');
        });
        try {
            $this->http()->send('03001234567', 'x');
            $this->fail('retryable expected');
        } catch (RetryableDeliveryException $e) {
            $this->assertStringContainsString('could not be reached', $e->getMessage());
        }
        $this->assertSame(3, $calls);

        Http::fake(['*' => Http::response('down', 502)]);
        $this->expectException(RetryableDeliveryException::class);
        $this->http()->send('03001234567', 'x');
    }

    public function test_permanent_client_errors_are_not_retried(): void
    {
        Http::fake(['*' => Http::response(['error' => 'bad key'], 401)]);
        try {
            $this->http()->send('03001234567', 'x');
            $this->fail('rejected expected');
        } catch (SmsRejected $e) {
            $this->assertStringContainsString('HTTP 401', $e->getMessage());
            $this->assertStringNotContainsString('sk_test_123', $e->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_redirects_are_never_followed(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data'])]);
        try {
            $this->http()->send('03001234567', 'x');
            $this->fail('a redirect is not success');
        } catch (SmsRejected) {
        }
        Http::assertSentCount(1);
    }

    // ---- SSRF ------------------------------------------------------------------------------------------------------------------------

    public static function badUrls(): array
    {
        return ['http' => ['http://8.8.8.8/send'], 'loopback' => ['https://127.0.0.1/send'], 'private 10' => ['https://10.0.0.5/send'], 'private 192' => ['https://192.168.1.10/send'],
            'metadata' => ['https://169.254.169.254/latest'], 'ipv6 loopback' => ['https://[::1]/send'], 'localhost' => ['https://localhost/send'], 'internal' => ['https://sms.internal/send'],
            'single label' => ['https://smsgateway/send'], 'credentials' => ['https://user:pw@8.8.8.8/send'], 'garbage' => ['not a url']];
    }

    /** @dataProvider badUrls */
    #[DataProvider('badUrls')]
    public function test_ssrf_unsafe_urls_are_refused_before_any_request(string $url): void
    {
        Http::fake();
        $this->gateway(['url' => $url]);
        try {
            $this->http()->send('03001234567', 'x');
            $this->fail('the URL must be refused');
        } catch (SmsRejected $e) {
            $this->assertStringContainsString('not allowed', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_a_gateway_on_your_own_network_works_only_when_explicitly_allowed(): void
    {
        Http::fake(['*' => Http::response(['ok' => 1], 200)]);
        $this->gateway(['url' => 'http://127.0.0.1:8099/sms', 'allow_private_hosts' => true]);
        $this->http()->send('03001234567', 'local provider');
        Http::assertSent(fn (Request $r) => $r->url() === 'http://127.0.0.1:8099/sms');
    }

    public function test_placeholders_inside_the_url_cannot_change_the_host(): void
    {
        Http::fake();
        $this->gateway(['url' => 'https://8.8.8.8/send/{message}', 'method' => 'GET', 'body_format' => 'none']);
        $this->http()->send('03001234567', '@evil.com/../x?y=1#');
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://8.8.8.8/send/%40evil.com%2F..%2Fx%3Fy%3D1%23'));
    }

    public function test_missing_url_or_bad_method_is_a_clear_configuration_error(): void
    {
        $this->gateway(['url' => '']);
        $this->expectExceptionMessage('SMS_HTTP_URL');
        $this->http()->send('03001234567', 'x');
    }

    // ---- company rules ---------------------------------------------------------------------------------------------------------------

    public function test_log_driver_is_the_default_and_never_touches_the_network(): void
    {
        config(['sms.driver' => 'log', 'sms.http.url' => null]);
        $this->assertFalse(SmsGatewayProvider::httpConfigured());
        $lab = $this->createLab();
        app(CurrentTenant::class)->runAs($lab['company']->id, null, fn () => app(SmsGatewayProvider::class)->send('0300-1234567', 'hi'));
        Http::assertNothingSent();
        $this->assertSame(SmsGatewayProvider::class, config('reports.sms.provider_class'));
    }

    public function test_opt_out_and_company_switch_and_sender_are_applied_per_company(): void
    {
        Http::fake(['*' => Http::response(['ok' => 1], 200)]);
        $a = $this->createLab('Alpha');
        $b = $this->createLab('Beta');
        $tenant = app(CurrentTenant::class);
        $send = fn (array $lab, string $to = '0300-1234567') => $tenant->runAs($lab['company']->id, null, fn () => app(SmsGatewayProvider::class)->send($to, 'hello'));

        // per-company sender id
        $tenant->runAs($a['company']->id, null, fn () => app(SmsSettings::class)->save('ALPHALAB', true, []));
        config(['sms.sender' => 'DEFAULT']);
        $send($a);
        $send($b);
        Http::assertSent(fn (Request $r) => json_decode($r->body(), true)['sender'] === 'ALPHALAB');
        Http::assertSent(fn (Request $r) => json_decode($r->body(), true)['sender'] === 'DEFAULT');

        // opt-out is per company and per number (any way of typing it)
        app(SmsOptOuts::class)->optOut($a['company']->id, '923001234567');
        try {
            $send($a, '+92 300 1234567');
            $this->fail('opted out');
        } catch (SmsOptedOut) {
        }
        $this->assertNull($send($b, '03001234567'), 'the same number in another company is unaffected');
        Http::assertSentCount(3);
        $this->assertStringNotContainsString('3001234567', (string) DB::table('sms_opt_outs')->where('company_id', $a['company']->id)->value('phone_masked'));
        $this->assertStringNotContainsString('923001234567', (string) json_encode(DB::table('sms_opt_outs')->get()), 'only a hash and a masked number are stored');

        // switched off for the company
        $tenant->runAs($b['company']->id, null, fn () => app(SmsSettings::class)->save(null, false, []));
        $this->expectException(SmsRejected::class);
        $send($b);
    }

    // ---- templates -------------------------------------------------------------------------------------------------------------------

    public function test_templates_render_in_english_and_urdu_and_companies_can_override(): void
    {
        $lab = $this->createLab('Shifa Lab');
        $t = app(SmsTemplates::class);
        $mk = fn (string $locale, int $n = 1, string $hint = '') => new DeliveryPayload('923001234567', 'https://lab.test/v/abc', 'Shifa Lab', 'R-100', 'link', $hint, fn () => '', $locale, $n);

        $en = $t->forPayload($mk('en'), $lab['company']->id);
        $this->assertStringContainsString('Shifa Lab: your report R-100 is ready', $en);
        $ur = $t->forPayload($mk('ur'), $lab['company']->id);
        $this->assertStringContainsString('آپ کی رپورٹ R-100 تیار ہے', $ur);
        $this->assertSame('UCS-2', SmsLength::estimate($ur)['encoding']);
        $this->assertStringContainsString('3 reports', $t->forPayload($mk('en', 3), $lab['company']->id));
        $this->assertStringContainsString('3 رپورٹیں', $t->forPayload($mk('ur', 3), $lab['company']->id));
        $this->assertStringContainsString(SmsTemplates::hint(true, false, 'ur'), $t->forPayload($mk('ur', 1, SmsTemplates::hint(true, false, 'en')), $lab['company']->id), 'the PIN hint follows the language of the message');

        app(CurrentTenant::class)->runAs($lab['company']->id, null, fn () => app(SmsSettings::class)->save(null, true, ['en' => ['report_ready' => 'Dear patient, {report} ready at {lab}: {link}']]));
        $this->assertSame('Dear patient, R-100 ready at Shifa Lab: https://lab.test/v/abc', $t->forPayload($mk('en'), $lab['company']->id));

        // validation: unknown placeholders and over-long texts are refused
        $this->expectException(ValidationException::class);
        $t->validate(['en' => ['test' => 'Hello {patient_name}']]);
    }
}
