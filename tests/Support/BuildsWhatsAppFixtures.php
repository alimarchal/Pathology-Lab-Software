<?php

namespace Tests\Support;

use App\Models\Messaging\WhatsAppMessage;
use App\Services\Messaging\WhatsApp\PhoneNumber;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** WhatsApp Cloud API test world: keys configured, Http faked (never a real request), signed webhook helper. */
trait BuildsWhatsAppFixtures
{
    protected string $appSecret = 'test-app-secret-0123456789';

    protected function configureWhatsApp(array $override = []): void
    {
        Cache::flush();
        Http::preventStrayRequests();
        config([
            'whatsapp.enabled' => true, 'whatsapp.provider' => 'cloud', 'whatsapp.phone_number_id' => '1234567890', 'whatsapp.business_account_id' => '987654321',
            'whatsapp.access_token' => 'EAAB-secret-token-value', 'whatsapp.app_secret' => $this->appSecret, 'whatsapp.verify_token' => 'verify-me-please',
            'whatsapp.api_version' => 'v22.0', 'whatsapp.base_url' => 'https://graph.facebook.com', 'whatsapp.daily_cap' => 1000, 'whatsapp.rate_per_minute' => 0,
            'whatsapp.backoff' => [1, 2, 3], 'whatsapp.tries' => 3,
            'reports.whatsapp.token' => null, 'reports.whatsapp.phone_number_id' => null,
        ] + $override);
    }

    protected function fakeGraphSend(string $wamid = 'wamid.TEST1'): void
    {
        $n = 0;
        Http::fake(['graph.facebook.com/*/messages' => function () use ($wamid, &$n) {
            // every real message has its own id: the first keeps the given one
            return Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => $n++ === 0 ? $wamid : $wamid.'.'.$n]]], 200);
        }]);
    }

    /** POST a signed (or forged) webhook body. */
    protected function webhook(array $payload, ?string $secret = null, ?string $signatureOverride = null)
    {
        $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $sig = $signatureOverride ?? 'sha256='.hash_hmac('sha256', $raw, $secret ?? $this->appSecret);

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $sig, 'HTTP_ACCEPT' => 'application/json'], $raw);
    }

    protected function statusPayload(string $wamid, string $status, ?int $ts = null, array $errors = []): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['id' => '987654321', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '923001112233', 'phone_number_id' => '1234567890'],
            'statuses' => [['id' => $wamid, 'status' => $status, 'timestamp' => (string) ($ts ?? time()), 'recipient_id' => '923001234567'] + ($errors ? ['errors' => $errors] : [])],
        ]]]]]];
    }

    protected function inboundPayload(string $from, string $text, string $id = 'wamid.IN1', ?int $ts = null): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['id' => '987654321', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1234567890'],
            'contacts' => [['profile' => ['name' => 'Someone'], 'wa_id' => $from]],
            'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string) ($ts ?? time()), 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]];
    }

    /** A stored outbound message of a lab (already "sent"), as the sender leaves it. */
    protected function sentMessage(array $lab, string $wamid, string $phone = '03001234567', array $attrs = []): string
    {
        $digits = PhoneNumber::digits($phone);

        return $this->ins('whatsapp_messages', $attrs + [
            'company_id' => $lab['company']->id, 'direction' => 'out', 'purpose' => 'report_ready', 'kind' => 'template', 'recipient_hash' => PhoneNumber::hash($lab['company']->id, $digits),
            'recipient_masked' => PhoneNumber::mask($digits), 'recipient_encrypted' => encrypt($digits), 'status' => 'sent', 'provider_ref' => $wamid, 'sent_at' => now(),
        ]);
    }

    protected function message(string $id): object
    {
        return DB::table('whatsapp_messages')->where('id', $id)->first();
    }

    protected function messageByRef(string $ref): ?WhatsAppMessage
    {
        return $this->asSystem(fn () => WhatsAppMessage::query()->where('provider_ref', $ref)->first());
    }
}
