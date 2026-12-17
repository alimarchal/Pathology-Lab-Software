<?php

namespace App\Services\Reports;

use App\Models\Result\Report;
use App\Models\Result\ReportAccessToken;
use App\Models\User;
use App\Services\ReportAccessService;

/**
 * The link behind the QR printed on every page: /verify/{token id}.{secret}. It carries no patient, order or report id - only a token
 * whose secret is derived from the token id, so the same URL can be rebuilt for every re-render of the same version.
 * Scope: verify (validity page) + view (after the patient proves the date of birth, the page offers the PDF).
 */
class VerificationLinks
{
    public function __construct(private readonly ReportAccessService $access) {}

    public function ensureVerificationLink(Report $report, ?User $by = null): string
    {
        $token = $report->verify_token_id ? ReportAccessToken::query()->whereKey($report->verify_token_id)->first() : null;

        if ($token === null || $token->revoked_at !== null) {
            $issued = $this->access->issueDerived(
                $report, ['verify', 'view'], now()->addYears(max(1, (int) config('reports.verify.ttl_years', 10))), requireDob: true, by: $by,
            );
            $report->forceFill(['verify_token_id' => $issued['token']->getKey()])->save();
            $token = $issued['token'];
        }

        return $this->url($this->access->linkKey($token));
    }

    public function verificationUrl(Report $report): ?string
    {
        if (! $report->verify_token_id) {
            return $this->ensureVerificationLink($report);
        }

        $token = ReportAccessToken::query()->whereKey($report->verify_token_id)->first();
        $key = $token ? $this->access->linkKey($token) : null;

        return $key ? $this->url($key) : $this->ensureVerificationLink($report);
    }

    /** Printed QR codes of the old link stop working (lost / copied report); the new URL is what a re-render prints. */
    public function reissue(Report $report, User $by): string
    {
        if ($report->verify_token_id && ($old = ReportAccessToken::query()->whereKey($report->verify_token_id)->first())) {
            $this->access->revoke($old, $by);
        }

        $report->forceFill(['verify_token_id' => null])->save();

        return $this->ensureVerificationLink($report, $by);
    }

    public function url(string $linkKey): string
    {
        return route('reports.verify.show', ['key' => $linkKey]);
    }
}
