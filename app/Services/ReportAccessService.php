<?php

namespace App\Services;

use App\Models\Result\Report;
use App\Models\Result\ReportAccessToken;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Issues and checks the signed links behind the report QR code / WhatsApp message.
 * Link form: "{token id}.{secret}". Only sha256(secret) is stored. A token can verify authenticity only ("verify") or open the
 * report ("view"/"download") after a PIN and/or date-of-birth check; wrong answers lock the token for a while.
 */
class ReportAccessService
{
    public const MAX_ATTEMPTS = 5;

    public const LOCK_MINUTES = 15;

    /**
     * @param  list<string>  $scopes  verify | view | download
     * @return array{token: ReportAccessToken, link_key: string, pin: ?string}
     */
    public function issue(Report $report, array $scopes = ['verify'], ?CarbonInterface $expiresAt = null, bool $requireDob = false, bool $withPin = false, ?User $by = null, ?string $deliveryId = null): array
    {
        $secret = Str::random(40);
        $pin = $withPin ? (string) random_int(100000, 999999) : null;

        $token = (new ReportAccessToken([
            'report_id' => $report->getKey(),
            'delivery_id' => $deliveryId,
            'scopes' => array_values(array_unique($scopes)),
            'expires_at' => $expiresAt ?? now()->addDays(30),
            'require_dob' => $requireDob,
            'created_by' => $by?->getKey(),
        ]))->forceFill(['token_hash' => hash('sha256', $secret), 'pin_hash' => $pin === null ? null : Hash::make($pin)]);
        $token->save();

        return ['token' => $token, 'link_key' => $token->getKey().'.'.$secret, 'pin' => $pin];
    }

    /** Find a live token from the public link key (system lookup: the visitor has no tenant). Returns null for anything unusable. */
    public function locate(string $linkKey): ?ReportAccessToken
    {
        if (substr_count($linkKey, '.') !== 1) {
            return null;
        }

        [$id, $secret] = explode('.', $linkKey);

        if (! Str::isUuid($id) || strlen($secret) < 32) {
            return null;
        }

        $token = app(CurrentTenant::class)->withoutTenancy(fn () => ReportAccessToken::query()->whereKey($id)->where('token_hash', hash('sha256', $secret))->first());

        if ($token === null || $token->revoked_at !== null || $token->expires_at->isPast()) {
            return null;
        }

        return $token;
    }

    /**
     * Check the visitor's proof for a scope. Counts failures and locks the token after MAX_ATTEMPTS.
     */
    public function authorise(ReportAccessToken $token, string $scope, ?string $pin = null, ?string $dob = null): bool
    {
        return app(CurrentTenant::class)->withoutTenancy(function () use ($token, $scope, $pin, $dob) {
            $fresh = ReportAccessToken::query()->whereKey($token->getKey())->lockForUpdate()->first();

            if ($fresh === null || $fresh->revoked_at !== null || $fresh->expires_at->isPast() || ! in_array($scope, $fresh->scopes, true)) {
                return false;
            }

            if ($fresh->locked_until !== null && $fresh->locked_until->isFuture()) {
                return false;
            }

            $ok = true;

            if ($scope !== 'verify') {
                if ($fresh->pin_hash !== null) {
                    $ok = $ok && $pin !== null && Hash::check($pin, $fresh->pin_hash);
                }

                if ($fresh->require_dob) {
                    $ok = $ok && $dob !== null && $this->patientDob($fresh) === $dob;
                }
            }

            $fresh->forceFill($ok
                ? ['failed_attempts' => 0, 'locked_until' => null, 'access_count' => $fresh->access_count + 1, 'last_accessed_at' => now(), 'last_ip' => request()?->ip()]
                : ['failed_attempts' => $fresh->failed_attempts + 1, 'locked_until' => $fresh->failed_attempts + 1 >= self::MAX_ATTEMPTS ? now()->addMinutes(self::LOCK_MINUTES) : $fresh->locked_until])->save();

            return $ok;
        });
    }

    public function revoke(ReportAccessToken $token, User $by): void
    {
        $token->forceFill(['revoked_at' => now(), 'revoked_by' => $by->getKey()])->save();
    }

    private function patientDob(ReportAccessToken $token): ?string
    {
        return DB::table('reports as r')
            ->join('orders as o', 'o.id', '=', 'r.order_id')
            ->join('patients as p', 'p.id', '=', 'o.patient_id')
            ->where('r.id', $token->report_id)->where('r.company_id', $token->company_id)
            ->value('p.dob');
    }
}
