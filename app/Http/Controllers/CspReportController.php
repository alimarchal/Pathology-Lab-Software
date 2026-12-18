<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/** Receives browser CSP violation reports. Only directive + origin-level data is logged (never full URLs, which can carry tokens or PHI). */
class CspReportController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $raw = json_decode(mb_substr($request->getContent(), 0, 20000), true);
        $report = is_array($raw) ? ($raw['csp-report'] ?? $raw[0]['body'] ?? $raw) : [];

        if (is_array($report)) {
            // untrusted browser input: control characters (log forging) are stripped and every value is cut short
            $clean = fn ($v, int $max = 60) => is_string($v) ? mb_substr((string) preg_replace('/[\x00-\x1F\x7F\x{2028}\x{2029}]+/u', '', $v), 0, $max) : null;
            $origin = fn ($u) => is_string($u) ? $clean(parse_url($u, PHP_URL_SCHEME) ? parse_url($u, PHP_URL_SCHEME).'://'.parse_url($u, PHP_URL_HOST) : $u, 40) : null;
            Log::warning('csp_violation', [
                'directive' => $clean($report['effective-directive'] ?? $report['violated-directive'] ?? $report['effectiveDirective'] ?? null),
                'blocked' => $origin($report['blocked-uri'] ?? $report['blockedURL'] ?? null),
                'document' => $origin($report['document-uri'] ?? $report['documentURL'] ?? null),
            ]);
        }

        return response()->noContent();
    }
}
