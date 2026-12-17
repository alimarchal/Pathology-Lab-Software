<?php

namespace App\Services\Access;

use App\Models\User;
use App\Support\Security\Totp;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Optional TOTP second factor (scaffolding): enrol -> confirm with a first code -> required at login (web, portal, API) afterwards. */
class TwoFactorService
{
    public function __construct(private readonly AccessAudit $audit) {}

    /** @return array{secret: string, otpauth_uri: string} the secret is shown ONCE for the QR code; it is stored encrypted */
    public function begin(User $user): array
    {
        $secret = Totp::generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();

        return ['secret' => $secret, 'otpauth_uri' => Totp::uri($secret, $user->email, config('app.name', 'Lab'))];
    }

    /** @return list<string> one-time recovery codes (shown once; stored encrypted) */
    public function confirm(User $user, string $code): array
    {
        if ($user->two_factor_secret === null || ! Totp::verify($user->two_factor_secret, $code)) {
            throw ValidationException::withMessages(['code' => 'That code is not valid.']);
        }

        $codes = collect(range(1, 8))->map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)))->all();
        $user->forceFill(['two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => $codes])->save();
        $this->audit->log('two_factor_enabled', $user->getMorphClass(), $user->id, null, [], $user->company_id);

        return $codes;
    }

    public function disable(User $user): void
    {
        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();
        $this->audit->log('two_factor_disabled', $user->getMorphClass(), $user->id, null, [], $user->company_id);
    }

    /** A TOTP code OR an unused recovery code (consumed on use). */
    public function check(User $user, string $code): bool
    {
        if (! $user->hasTwoFactorEnabled()) {
            return true;
        }

        if (Totp::verify($user->two_factor_secret, $code)) {
            return true;
        }

        $codes = $user->two_factor_recovery_codes ?? [];
        $normalised = Str::lower(trim($code));
        $match = collect($codes)->first(fn ($c) => hash_equals($c, $normalised));

        if ($match === null) {
            return false;
        }

        $user->forceFill(['two_factor_recovery_codes' => array_values(array_diff($codes, [$match]))])->save();

        return true;
    }
}
