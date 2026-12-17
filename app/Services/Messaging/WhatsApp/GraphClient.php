<?php

namespace App\Services\Messaging\WhatsApp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin Meta Graph API client. Official request shapes:
 *   POST {base}/{version}/{phone-number-id}/messages   {"messaging_product":"whatsapp","to":"92300...","type":"template|text|document|image", ...}
 *   POST {base}/{version}/{phone-number-id}/media      multipart: file, type, messaging_product=whatsapp   -> {"id": "..."}
 *   GET  {base}/{version}/{waba-id}/message_templates?fields=name,status,language,category,rejected_reason
 * Reply to a send: {"messages":[{"id":"wamid.XXX"}]} or {"error":{"message","type","code","error_subcode","error_data"}}.
 * The token is attached here and nowhere else; error texts are scrubbed of secrets before they leave this class.
 */
class GraphClient
{
    /** Cloud API error codes that mean "try again later" (rate limit, temporary outage). */
    private const RETRYABLE_CODES = [4, 80007, 130429, 131016, 131048, 131056, 133004, 133016, 1, 2];

    public function __construct(private readonly WhatsAppConfig $cfg) {}

    private function http(): PendingRequest
    {
        return Http::withToken((string) $this->cfg->token())->acceptJson()->timeout($this->cfg->timeout());
    }

    public function url(string $path): string
    {
        return $this->cfg->baseUrl().'/'.$this->cfg->apiVersion().'/'.ltrim($path, '/');
    }

    /**
     * Send one message body. Returns the wamid; throws WhatsAppRetryable for transient problems and WhatsAppRejected for permanent ones.
     *
     * @param  array<string, mixed>  $body
     */
    public function send(array $body): string
    {
        $response = $this->call(fn () => $this->http()->asJson()->post($this->url($this->cfg->phoneNumberId().'/messages'), ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual'] + $body));

        $id = $response->json('messages.0.id');

        return $id ? (string) $id : throw new WhatsAppRejected('WhatsApp API answered without a message id.');
    }

    /** Upload a document/image so it can be sent by id (Meta hosts it for 30 days). */
    public function uploadMedia(string $bytes, string $mime, string $filename): string
    {
        $response = $this->call(fn () => $this->http()->attach('file', $bytes, $filename, ['Content-Type' => $mime])
            ->post($this->url($this->cfg->phoneNumberId().'/media'), ['messaging_product' => 'whatsapp', 'type' => $mime]));
        $id = $response->json('id');

        return $id ? (string) $id : throw new WhatsAppRejected('WhatsApp API did not accept the file.');
    }

    /**
     * Read-only GET used by the diagnostics. Never throws for HTTP errors: returns [ok, status, json].
     *
     * @param  array<string, scalar>  $query
     * @return array{ok: bool, status: int, json: array<string, mixed>, offline: bool}
     */
    public function get(string $path, array $query = []): array
    {
        try {
            $r = $this->http()->get($this->url($path), $query);
        } catch (ConnectionException) {
            return ['ok' => false, 'status' => 0, 'json' => [], 'offline' => true];
        }

        return ['ok' => $r->successful(), 'status' => $r->status(), 'json' => (array) $r->json(), 'offline' => false];
    }

    /** @param  callable(): Response  $fn */
    private function call(callable $fn): Response
    {
        try {
            $response = $fn();
        } catch (ConnectionException $e) {
            throw new WhatsAppRetryable('WhatsApp API unreachable', 0, $e);
        }

        if ($response->successful()) {
            return $response;
        }

        $code = (int) $response->json('error.code', 0);
        $message = $this->cfg->scrub((string) $response->json('error.message', 'HTTP '.$response->status()));

        if ($response->status() === 429 || $response->serverError() || in_array($code, self::RETRYABLE_CODES, true)) {
            throw new WhatsAppRetryable('WhatsApp API temporary error '.$code);
        }

        // 4xx: bad number, unapproved template, expired token ... retrying cannot help; the provider text holds no PHI
        throw new WhatsAppRejected('WhatsApp API rejected the message (code '.$code.'): '.mb_substr($message, 0, 200), (string) $code);
    }
}
