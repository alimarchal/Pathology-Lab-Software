<?php

namespace App\Http\Controllers\Integrations;

use App\Http\Controllers\Controller;
use App\Services\Messaging\WhatsApp\WebhookProcessor;
use App\Services\Messaging\WhatsApp\WhatsAppConfig;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Meta -> us. GET = one-time subscription handshake (hub.challenge); POST = events, accepted ONLY with a valid X-Hub-Signature-256
 * (HMAC-SHA256 of the raw body with the app secret). Any failure answers a bare 403: no hint what was wrong, nothing is processed.
 */
class WhatsAppWebhookController extends Controller
{
    private const MAX_BYTES = 2_000_000;

    public function verify(Request $request, WhatsAppConfig $cfg): Response
    {
        $expected = $cfg->verifyToken();
        $given = (string) $request->query('hub_mode', $request->query('hub.mode', ''));
        $token = (string) $request->query('hub_verify_token', $request->query('hub.verify_token', ''));
        $challenge = (string) $request->query('hub_challenge', $request->query('hub.challenge', ''));

        if ($expected === null || $given !== 'subscribe' || $challenge === '' || ! hash_equals($expected, $token)) {
            return response('Forbidden', 403);
        }

        return response($challenge, 200, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request, WhatsAppConfig $cfg, WebhookProcessor $processor): Response
    {
        $secret = $cfg->appSecret();
        $raw = $request->getContent();
        $header = (string) $request->header('X-Hub-Signature-256', '');

        if ($secret === null || strlen($raw) > self::MAX_BYTES || ! str_starts_with($header, 'sha256=')
            || ! hash_equals(hash_hmac('sha256', $raw, $secret), substr($header, 7))) {
            Log::warning('whatsapp.webhook.rejected', ['reason' => $secret === null ? 'no_app_secret' : 'bad_signature', 'ip' => $request->ip()]);

            return response('Forbidden', 403);
        }

        $payload = json_decode($raw, true);

        if (! is_array($payload) || ($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return response('EVENT_RECEIVED', 200); // valid signature, nothing we handle (e.g. another Meta product): acknowledge
        }

        $processor->handle($payload);

        return response('EVENT_RECEIVED', 200);
    }
}
