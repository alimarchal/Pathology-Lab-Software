<?php

namespace App\Services\Ai\Providers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** Shared HTTP plumbing: timeouts, no redirects, retry with back-off on 429 / 5xx / connection errors, sanitised errors. */
abstract class HttpAiProvider implements AiProvider
{
    /** @param  array<string, mixed>  $config  name, model, key, base_url, ... */
    public function __construct(protected array $config) {}

    public function name(): string
    {
        return (string) $this->config['name'];
    }

    public function model(): string
    {
        return (string) $this->config['model'];
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $body
     * @return array{0: array<string, mixed>, 1: int, 2: int} decoded json, latency ms, attempts
     */
    protected function post(string $url, array $headers, array $body): array
    {
        $http = (array) config('ai.http');
        $tries = max(1, (int) ($http['tries'] ?? 3));
        $backoff = (array) ($http['backoff_ms'] ?? [500, 2000, 5000]);
        $started = hrtime(true);
        $last = null;

        for ($attempt = 1; $attempt <= $tries; $attempt++) {
            $wait = (int) ($backoff[min($attempt - 1, max(count($backoff) - 1, 0))] ?? 500);

            try {
                $res = Http::withHeaders($headers)->withOptions(['curl' => (array) ($this->config['curl_options'] ?? [])])->acceptJson()->asJson()->withoutRedirecting()
                    ->timeout((int) ($http['timeout'] ?? 60))->connectTimeout((int) ($http['connect_timeout'] ?? 10))
                    ->post($url, $body);
            } catch (ConnectionException $e) {
                $last = new AiProviderException('Connection to the AI provider failed or timed out.', 'transport', null, true);
                $attempt < $tries && Sleep::for($wait)->milliseconds();

                continue;
            }

            if ($res->successful()) {
                $json = $res->json();

                if (! is_array($json)) {
                    throw new AiProviderException('The AI provider returned a non-JSON body.', 'invalid_response', $res->status());
                }

                return [$json, (int) ((hrtime(true) - $started) / 1_000_000), $attempt];
            }

            $status = $res->status();
            $message = $this->errorMessage($res->json());

            if ($status === 429 || $status >= 500) {
                $last = new AiProviderException("HTTP {$status}".($message ? ": {$message}" : ''), $status === 429 ? 'rate_limited' : 'server', $status, true);
                $retryAfter = (int) $res->header('Retry-After');
                $retryAfter > 0 && $wait = min($retryAfter, (int) ($http['max_retry_after'] ?? 10)) * 1000;
                $attempt < $tries && Sleep::for($wait)->milliseconds();

                continue;
            }

            $kind = in_array($status, [401, 403], true) ? 'auth' : 'http';

            throw new AiProviderException("HTTP {$status}".($message ? ": {$message}" : ''), $kind, $status, false);
        }

        throw $last ?? new AiProviderException('The AI provider could not be reached.', 'transport', null, true);
    }

    /** @param  mixed  $json */
    private function errorMessage($json): ?string
    {
        $m = is_array($json) ? ($json['error']['message'] ?? $json['error'] ?? $json['message'] ?? null) : null;

        return is_string($m) ? mb_substr(preg_replace('/\s+/', ' ', $m) ?? '', 0, 200) : null;
    }

    protected function key(): string
    {
        $key = (string) ($this->config['key'] ?? '');

        if ($key === '') {
            throw new AiProviderException('No API key is configured for this provider.', 'auth', null, false);
        }

        return $key;
    }

    protected function base(): string
    {
        return rtrim((string) ($this->config['base_url'] ?? ''), '/');
    }
}
