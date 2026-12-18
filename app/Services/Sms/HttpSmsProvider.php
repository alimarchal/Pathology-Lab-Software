<?php

namespace App\Services\Sms;

use App\Services\Ai\UrlGuard;
use App\Services\Reports\Delivery\RetryableDeliveryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Generic HTTP SMS gateway driven entirely by configuration (config/sms.php, values from .env): URL, method, headers, body template with
 * {to} {message} {sender}, and a success rule (status codes and/or a JSON path). One class covers most Pakistani and international providers.
 *
 * Safety: the URL passes UrlGuard (https only, public hosts only, address pinned against DNS rebinding) unless SMS_ALLOW_PRIVATE_HOSTS=true is set on purpose
 * for a gateway on your own network; redirects are never followed; every call has a timeout; the number and the text are never logged;
 * error messages shown to staff contain the status code and (optionally) the provider's own short error text, never the request.
 */
class HttpSmsProvider
{
    /**
     * @return string|null the provider's message id when the response carries one
     *
     * @throws SmsRejected permanent refusal or bad configuration
     * @throws RetryableDeliveryException the gateway or network is temporarily unavailable (after the in-call retries)
     */
    public function send(string $to, string $message, ?string $sender = null): ?string
    {
        $cfg = (array) config('sms.http');
        $url = trim((string) ($cfg['url'] ?? ''));

        if ($url === '') {
            throw new SmsRejected('The SMS gateway URL is not set (SMS_HTTP_URL).');
        }

        $num = SmsNumber::parse($to);
        $vars = ['to' => SmsNumber::format($to, (string) ($cfg['number_format'] ?? 'digits')), 'to_digits' => $num['digits'], 'to_e164' => $num['e164'], 'to_national' => $num['national'], 'message' => $message, 'sender' => (string) ($sender ?? '')];
        $allowPrivate = (bool) ($cfg['allow_private_hosts'] ?? false);
        $method = strtoupper((string) ($cfg['method'] ?? 'POST'));

        if (! in_array($method, ['GET', 'POST', 'PUT'], true)) {
            throw new SmsRejected('SMS_HTTP_METHOD must be GET, POST or PUT.');
        }

        $finalUrl = $this->fill($url, $vars, 'url');

        try {
            UrlGuard::assertAllowed($this->probeUrl($url), $allowPrivate);
            $curl = UrlGuard::pinOptions($this->probeUrl($url), $allowPrivate);
        } catch (InvalidArgumentException $e) {
            throw new SmsRejected('The SMS gateway URL is not allowed: '.rtrim($e->getMessage(), '.').'.');
        }

        $format = (string) ($cfg['body_format'] ?? 'json');
        $headers = $this->headers($cfg['headers'] ?? null, $vars);
        $request = $this->pending($cfg, $curl, $headers);
        $body = $method === 'GET' || $format === 'none' ? null : $this->fill((string) ($cfg['body'] ?? ''), $vars, $format === 'form' ? 'form' : 'json');

        $tries = max(1, (int) ($cfg['tries'] ?? 3));
        $backoff = array_values((array) ($cfg['backoff_ms'] ?? [500, 1500]));
        $response = null;
        $transient = 'The SMS gateway is temporarily unavailable.';

        for ($attempt = 0; $attempt < $tries; $attempt++) {
            if ($attempt > 0) {
                usleep(max(0, (int) ($backoff[min($attempt - 1, count($backoff) - 1)] ?? 0)) * 1000);
            }

            try {
                $response = $this->call($request, $method, $finalUrl, $body, $format);
            } catch (ConnectionException) {
                $response = null;
                $transient = 'The SMS gateway could not be reached (timeout or connection error).';

                continue;
            }

            if (in_array($response->status(), [408, 425, 429], true) || $response->status() >= 500) {
                $transient = "The SMS gateway answered HTTP {$response->status()}.";
                $retryAfter = (int) $response->header('Retry-After');
                if ($retryAfter > 0 && $attempt + 1 < $tries) {
                    usleep(min($retryAfter, 5) * 1000000);
                }

                continue;
            }

            return $this->interpret($response, $cfg);
        }

        throw new RetryableDeliveryException($transient);
    }

    /** @param  array<string, mixed>  $cfg */
    private function interpret(Response $r, array $cfg): ?string
    {
        $statusOk = $this->statusMatches($r->status(), (string) ($cfg['success_status'] ?? '200-299'));
        $json = $r->json();
        $path = (string) ($cfg['success_json_path'] ?? '');
        $jsonOk = true;

        if ($path !== '') {
            $got = is_array($json) ? data_get($json, $path) : null;
            $expected = array_values(array_filter(array_map('trim', explode(',', (string) ($cfg['success_json_value'] ?? ''))), fn ($v) => $v !== ''));
            $jsonOk = $expected === [] ? (bool) $got : in_array(is_bool($got) ? ($got ? 'true' : 'false') : (string) $got, $expected, true);
        }

        if ($statusOk && $jsonOk) {
            $idPath = (string) ($cfg['message_id_path'] ?? '');
            $id = $idPath !== '' && is_array($json) ? data_get($json, $idPath) : null;

            return is_scalar($id) && (string) $id !== '' ? mb_substr((string) $id, 0, 120) : null;
        }

        $errPath = (string) ($cfg['error_path'] ?? '');
        $why = $errPath !== '' && is_array($json) && is_scalar(data_get($json, $errPath)) ? ': '.mb_substr(preg_replace('/\s+/', ' ', (string) data_get($json, $errPath)) ?? '', 0, 120) : '';

        throw new SmsRejected($statusOk ? "The SMS gateway did not accept the message{$why}." : "The SMS gateway refused the message (HTTP {$r->status()}){$why}.");
    }

    private function statusMatches(int $status, string $rule): bool
    {
        foreach (array_filter(array_map('trim', explode(',', $rule))) as $part) {
            if (preg_match('/^(\d{3})-(\d{3})$/', $part, $m) && $status >= (int) $m[1] && $status <= (int) $m[2]) {
                return true;
            }

            if (ctype_digit($part) && (int) $part === $status) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $cfg @param  array<int, mixed>  $curl @param  array<string, string>  $headers */
    private function pending(array $cfg, array $curl, array $headers): PendingRequest
    {
        return Http::withHeaders($headers)->withOptions(['curl' => $curl])->acceptJson()
            ->timeout(max(1, (int) ($cfg['timeout'] ?? 10)))->connectTimeout(max(1, (int) ($cfg['connect_timeout'] ?? 5)))->withoutRedirecting();
    }

    private function call(PendingRequest $request, string $method, string $url, ?string $body, string $format): Response
    {
        if ($method === 'GET') {
            return $request->get($url);
        }

        $request = $request->withBody((string) $body, $format === 'form' ? 'application/x-www-form-urlencoded' : 'application/json');

        return $method === 'PUT' ? $request->put($url) : $request->post($url);
    }

    /**
     * Replace {placeholders} with values escaped for the place they land: a JSON string, a form field or a URL part.
     *
     * @param  array<string, string>  $vars
     */
    private function fill(string $template, array $vars, string $context): string
    {
        return preg_replace_callback('/\{(\w+)\}/', function (array $m) use ($vars, $context): string {
            if (! array_key_exists($m[1], $vars)) {
                return $m[0];
            }

            $v = $vars[$m[1]];

            return match ($context) {
                'json' => substr((string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1),
                'form', 'url' => rawurlencode($v),
                'header' => str_replace(["\r", "\n"], '', $v),
                default => $v,
            };
        }, $template) ?? $template;
    }

    /** The URL with placeholders replaced by harmless public-looking text, so the host check sees the real host. */
    private function probeUrl(string $url): string
    {
        return $this->fill($url, ['to' => '0', 'to_digits' => '0', 'to_e164' => '0', 'to_national' => '0', 'message' => 'x', 'sender' => 'x'], 'url');
    }

    /** @param  array<string, string>  $vars @return array<string, string> */
    private function headers(mixed $raw, array $vars): array
    {
        $out = [];

        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $pairs = is_array($decoded) ? $decoded : $this->lines($raw);

            foreach ($pairs as $name => $value) {
                if (is_string($name) && preg_match('/^[A-Za-z0-9-]{1,60}$/', $name) && is_scalar($value)) {
                    $out[$name] = $this->fill((string) $value, $vars, 'header');
                }
            }
        }

        return $out;
    }

    /** @return array<string, string> "Name: value|Name2: value2" */
    private function lines(string $raw): array
    {
        $out = [];

        foreach (explode('|', $raw) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $out[trim($k)] = trim($v);
            }
        }

        return $out;
    }
}
