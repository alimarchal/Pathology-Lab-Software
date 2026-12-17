<?php

namespace App\Http\Middleware;

use App\Models\Inventory\Instrument;
use App\Services\Analyzer\AnalyzerSignature;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Machine-to-machine authentication of instrument gateways: X-Analyzer-Key (public id), X-Analyzer-Timestamp, X-Analyzer-Signature =
 * hex HMAC-SHA256(secret, "<timestamp>\n<raw body>"). One generic 401 for every failure (no oracle for key existence), failures are
 * throttled per IP, and the controller runs inside the instrument's own company/branch tenant context.
 */
class VerifyAnalyzerSignature
{
    public function __construct(private CurrentTenant $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $ipKey = 'analyzer-fail:'.$request->ip();
        if (RateLimiter::tooManyAttempts($ipKey, 30)) {
            return $this->deny(429, 'Too many failed attempts.');
        }

        $keyId = (string) $request->header('X-Analyzer-Key', '');
        $instrument = $keyId === '' || strlen($keyId) > 40 ? null : $this->tenant->withoutTenancy(fn () => Instrument::query()->where('api_key_id', $keyId)->where('is_active', true)->where('status', 'active')->first());
        $secret = $instrument?->api_secret;

        if ($instrument === null || ! is_string($secret) || ! AnalyzerSignature::verify($secret, (string) $request->header('X-Analyzer-Timestamp', ''), $request->getContent(), (string) $request->header('X-Analyzer-Signature', ''))) {
            RateLimiter::hit($ipKey, 60);

            return $this->deny(401, 'Invalid analyzer credentials.');
        }

        $limit = 'analyzer:'.$instrument->id;
        if (RateLimiter::tooManyAttempts($limit, 600)) {
            return $this->deny(429, 'Rate limit exceeded.');
        }
        RateLimiter::hit($limit, 60);

        $request->attributes->set('analyzer_instrument', $instrument);

        return $this->tenant->runAs((string) $instrument->company_id, (string) $instrument->branch_id, fn () => $next($request));
    }

    private function deny(int $status, string $message): Response
    {
        return response()->json(['error' => ['code' => $status === 401 ? 'unauthenticated' : 'throttled', 'message' => $message]], $status);
    }
}
