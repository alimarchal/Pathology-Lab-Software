<?php

namespace App\Services\Reports\Delivery;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * WhatsApp Business Cloud API (Meta), official request shape:
 *   POST {base}/{version}/{phone-number-id}/messages   Authorization: Bearer {token}
 *   {"messaging_product":"whatsapp","to":"923001234567","type":"template",
 *    "template":{"name":"report_ready","language":{"code":"en"},"components":[{"type":"body","parameters":[{"type":"text","text":"..."}]}]}}
 * Reply: {"messages":[{"id":"wamid.XXX"}]} or {"error":{"message","type","code","error_data"...}}.
 *
 * Business-initiated messages must use an APPROVED template. Create it in Meta Business Manager with a body of exactly three variables, e.g.
 *   "{{1}}: your report {{2}} is ready. Open it here: {{3}}"   (category: Utility)
 * and put its name in WHATSAPP_TEMPLATE. Credentials come from .env only (WHATSAPP_TOKEN, WHATSAPP_PHONE_NUMBER_ID).
 */
class WhatsAppCloudChannel implements ReportDeliveryChannel
{
    /** Cloud API error codes that mean "try again later" (rate limit, temporary outage). */
    private const RETRYABLE_CODES = [4, 80007, 130429, 131016, 131048, 131056, 133004, 133016, 1, 2];

    public function channel(): string
    {
        return 'whatsapp';
    }

    public function configured(): bool
    {
        return filled(config('reports.whatsapp.token')) && filled(config('reports.whatsapp.phone_number_id'));
    }

    public function send(DeliveryPayload $payload): DeliveryResult
    {
        if (! $this->configured()) {
            return DeliveryResult::failed('WhatsApp Cloud API is not configured (WHATSAPP_TOKEN / WHATSAPP_PHONE_NUMBER_ID).');
        }

        $cfg = config('reports.whatsapp');
        $url = rtrim((string) $cfg['base_url'], '/').'/'.$cfg['api_version'].'/'.$cfg['phone_number_id'].'/messages';

        try {
            $response = Http::withToken((string) $cfg['token'])->acceptJson()->timeout((int) $cfg['timeout'])->asJson()->post($url, [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $payload->recipient,
                'type' => 'template',
                'template' => [
                    'name' => $cfg['template'],
                    'language' => ['code' => $cfg['language']],
                    'components' => [[
                        'type' => 'body',
                        'parameters' => array_map(fn ($t) => ['type' => 'text', 'text' => $t], [$payload->labName, $payload->reportNo, $payload->link]),
                    ]],
                ],
            ]);
        } catch (ConnectionException $e) {
            throw new RetryableDeliveryException('WhatsApp API unreachable', 0, $e);
        }

        return $this->interpret($response);
    }

    private function interpret(Response $response): DeliveryResult
    {
        if ($response->successful()) {
            $id = $response->json('messages.0.id');

            return $id ? DeliveryResult::sent((string) $id) : DeliveryResult::failed('WhatsApp API answered without a message id.');
        }

        $code = (int) $response->json('error.code', 0);
        $message = (string) $response->json('error.message', 'HTTP '.$response->status());

        if ($response->status() === 429 || $response->serverError() || in_array($code, self::RETRYABLE_CODES, true)) {
            throw new RetryableDeliveryException('WhatsApp API temporary error '.$code);
        }

        // 4xx: bad number, unapproved template, expired token ... retrying cannot help; keep the provider text (it holds no PHI)
        return DeliveryResult::failed('WhatsApp API rejected the message (code '.$code.'): '.mb_substr($message, 0, 200));
    }
}
