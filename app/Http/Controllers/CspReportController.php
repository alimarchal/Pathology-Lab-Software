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
        $raw = json_decode($request->getContent(), true);
        $report = is_array($raw) ? ($raw['csp-report'] ?? $raw[0]['body'] ?? $raw) : [];

        if (is_array($report)) {
            $origin = fn ($u) => is_string($u) ? (parse_url($u, PHP_URL_SCHEME) ? parse_url($u, PHP_URL_SCHEME).'://'.parse_url($u, PHP_URL_HOST) : mb_substr($u, 0, 40)) : null;
            Log::warning('csp_violation', [
                'directive' => $report['effective-directive'] ?? $report['violated-directive'] ?? $report['effectiveDirective'] ?? null,
                'blocked' => $origin($report['blocked-uri'] ?? $report['blockedURL'] ?? null),
                'document' => $origin($report['document-uri'] ?? $report['documentURL'] ?? null),
            ]);
        }

        return response()->noContent();
    }
}
