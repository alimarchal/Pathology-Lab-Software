<?php

namespace App\Services\Access;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Checks a login + password for the API and the patient portal (the staff web login keeps its own session flow). Two throttles
 * (login+IP and login alone, so spreading attempts over many IPs does not help), constant-ish timing for unknown logins, only active
 * accounts of the requested type, and an audit row for failures and lockouts.
 */
class CredentialVerifier
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  'staff'|'patient'|null  $accountType  null = whichever the login belongs to */
    public function verify(Request $request, string $login, string $password, ?string $accountType, string $channel): User
    {
        $login = Str::lower(trim($login));
        $perIp = $channel.'-login:'.sha1($login.'|'.$request->ip());
        $perLogin = $channel.'-login-id:'.sha1($login);
        $max = (int) config('access.api.login_rate_limit', 10);

        if (RateLimiter::tooManyAttempts($perIp, $max) || RateLimiter::tooManyAttempts($perLogin, $max * 2)) {
            event(new Lockout($request));
            $this->auditFailure($login, $accountType, 'lockout');
            $seconds = max(RateLimiter::availableIn($perIp), RateLimiter::availableIn($perLogin));

            throw ValidationException::withMessages(['login' => __('auth.throttle', ['seconds' => $seconds, 'minutes' => ceil($seconds / 60)])])->status(429);
        }

        $user = User::query()->where('email', $login)->when($accountType, fn ($q) => $q->where('account_type', $accountType))->where('is_active', true)->first();
        $valid = Hash::check($password, $user?->password ?? self::dummyHash());

        if ($user === null || ! $valid) {
            RateLimiter::hit($perIp, 60);
            RateLimiter::hit($perLogin, 900);
            $this->auditFailure($login, $accountType, 'login_failed');

            throw ValidationException::withMessages(['login' => __('auth.failed')]);
        }

        RateLimiter::clear($perIp);
        RateLimiter::clear($perLogin);

        return $user;
    }

    private function auditFailure(string $login, ?string $accountType, string $event): void
    {
        $user = User::query()->where('email', $login)->when($accountType, fn ($q) => $q->where('account_type', $accountType))->first();

        if ($user?->company_id !== null) {
            $this->audit->custom($user->company_id, null, $event, $user->getMorphClass(), $user->id);
        }
    }

    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make(Str::random(32));
    }
}
