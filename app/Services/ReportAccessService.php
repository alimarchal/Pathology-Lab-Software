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

    public const DERIVED_SECRET_LENGTH = 24;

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

    /**
     * Same as issue(), but the secret is derived from the token id and the application key (HMAC), so the link can be rebuilt later
     * from the id alone: the QR printed on every page, and retried deliveries, never need the secret to be stored or queued.
     * A database leak still yields nothing usable (only sha256 of the secret is stored), and rotating APP_KEY invalidates such links.
     *
     * @param  list<string>  $scopes
     * @return array{token: ReportAccessToken, link_key: string, pin: ?string}
     */
    public function issueDerived(Report $report, array $scopes = ['verify'], ?CarbonInterface $expiresAt = null, bool $requireDob = false, bool $withPin = false, ?User $by = null, ?string $deliveryId = null): array
    {
        $id = (string) Str::uuid7();
        $secret = $this->derivedSecret($id);
        $pin = $withPin ? (string) random_int(100000, 999999) : null;

        $token = (new ReportAccessToken([
            'report_id' => $report->getKey(),
            'delivery_id' => $deliveryId,
            'scopes' => array_values(array_unique($scopes)),
            'expires_at' => $expiresAt ?? now()->addDays(30),
            'require_dob' => $requireDob,
            'created_by' => $by?->getKey(),
        ]))->forceFill(['id' => $id, 'token_hash' => hash('sha256', $secret), 'pin_hash' => $pin === null ? null : Hash::make($pin)]);
        $token->save();

        return ['token' => $token, 'link_key' => self::compactId($id).'.'.$secret, 'pin' => $pin];
    }

    public function derivedSecret(string $tokenId): string
    {
        $key = app('encrypter')->getKey();

        // 24 characters of URL-safe base64 = 144 bits of an HMAC: unguessable, and short enough to keep the printed QR code low-density.
        return substr(rtrim(strtr(base64_encode(hash_hmac('sha256', 'report-link|'.$tokenId, $key, true)), '+/', '-_'), '='), 0, self::DERIVED_SECRET_LENGTH);
    }

    /** UUID -> 22 URL-safe characters (the printed link carries the compact form). */
    public static function compactId(string $uuid): string
    {
        return rtrim(strtr(base64_encode((string) hex2bin(str_replace('-', '', $uuid))), '+/', '-_'), '=');
    }

    /** Inverse of compactId(); returns null for anything that is not a compact id. A canonical UUID is returned unchanged. */
    public static function expandId(string $id): ?string
    {
        if (Str::isUuid($id)) {
            return strtolower($id);
        }

        if (strlen($id) !== 22 || preg_match('/^[A-Za-z0-9_-]{22}$/', $id) !== 1) {
            return null;
        }

        $raw = base64_decode(strtr($id, '-_', '+/').'==', true);

        if ($raw === false || strlen($raw) !== 16) {
            return null;
        }

        $hex = bin2hex($raw);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }

    /** @return array{0: string, 1: string}|null [token uuid, secret] from a public link key (uuid.secret or compact.secret) */
    private function parseKey(string $linkKey): ?array
    {
        if (substr_count($linkKey, '.') !== 1) {
            return null;
        }

        [$id, $secret] = explode('.', $linkKey);
        $uuid = self::expandId($id);

        if ($uuid === null || strlen($secret) < 22 || strlen($secret) > 64 || preg_match('/^[A-Za-z0-9_-]+$/', $secret) !== 1) {
            return null;
        }

        return [$uuid, $secret];
    }

    /** The public link key of a token created with issueDerived(); null for tokens whose secret was random. */
    public function linkKey(ReportAccessToken $token): ?string
    {
        $secret = $this->derivedSecret($token->getKey());

        return hash_equals($token->token_hash, hash('sha256', $secret)) ? self::compactId($token->getKey()).'.'.$secret : null;
    }

    /** Like locate(), but also returns revoked / expired tokens so the public page can say "revoked" instead of "unknown". */
    public function locateAny(string $linkKey): ?ReportAccessToken
    {
        $parsed = $this->parseKey($linkKey);

        if ($parsed === null) {
            return null;
        }

        [$id, $secret] = $parsed;

        return app(CurrentTenant::class)->withoutTenancy(fn () => ReportAccessToken::query()->whereKey($id)->where('token_hash', hash('sha256', $secret))->first());
    }

    /** Find a live token from the public link key (system lookup: the visitor has no tenant). Returns null for anything unusable. */
    public function locate(string $linkKey): ?ReportAccessToken
    {
        $parsed = $this->parseKey($linkKey);

        if ($parsed === null) {
            return null;
        }

        [$id, $secret] = $parsed;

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

            if ($ok) {
                $fresh->forceFill(['failed_attempts' => 0, 'locked_until' => null, 'access_count' => $fresh->access_count + 1, 'last_accessed_at' => now(), 'last_ip' => request()?->ip()])->save();
            } else {
                $failed = $fresh->failed_attempts + 1;
                $lifetime = (int) $fresh->lifetime_failures + 1;
                $until = $failed >= self::MAX_ATTEMPTS ? now()->addMinutes(self::LOCK_MINUTES) : $fresh->locked_until;
                // a cumulative cap that never resets (a correct guess resets only failed_attempts): past it the link stays locked until it expires,
                // so a slow guesser cannot keep trying 5 times per lock window forever. The lab issues a new link.
                if ($lifetime >= (int) config('reports.verify.lifetime_attempts', 30)) {
                    $until = $fresh->expires_at;
                }
                $fresh->forceFill(['failed_attempts' => $failed, 'lifetime_failures' => $lifetime, 'locked_until' => $until])->save();
            }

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
