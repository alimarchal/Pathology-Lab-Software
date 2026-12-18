<?php

namespace App\Services\Referrer;

use App\Models\Party\Referrer;
use App\Models\Party\ReferrerPortalAccount;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Referring-doctor portal logins. Staff issue a login with a random temporary password that is returned ONCE (nothing recoverable is stored: only the
 * hash on `users`); the doctor must change it at first sign-in (the shared must_change_password mechanism) and it expires after
 * `lab.referrer_portal.temp_password_hours` (default 168). ONE active session per account (a second sign-in is refused until the first signs out, is
 * released by staff, or has been idle for `lab.referrer_portal.idle_minutes`, default 30). Five wrong passwords lock the account for 15 minutes
 * on top of the shared per-IP / per-login throttle (CredentialVerifier).
 */
class ReferrerPortalService
{
    public const DOMAIN = '@doctor.invalid';

    public const KINDS = ['doctor', 'clinic', 'hospital'];

    /** @return array{account: ReferrerPortalAccount, user: User, temp_password: string, login: string} */
    public function issue(Referrer $referrer, ?User $by = null): array
    {
        if (! in_array($referrer->kind, self::KINDS, true) || ! $referrer->is_active) {
            throw new DomainException('Only an active doctor, clinic or hospital can get a portal login.');
        }

        return DB::transaction(function () use ($referrer, $by) {
            // lock the referrer row so two simultaneous "issue" clicks cannot both create a login
            DB::table('referrers')->forCompany()->where('id', $referrer->getKey())->lockForUpdate()->value('id');

            if (ReferrerPortalAccount::query()->where('referrer_id', $referrer->getKey())->exists()) {
                throw new DomainException('This doctor already has a portal login; reset its password instead.');
            }

            $password = $this->newPassword();
            $login = Str::lower(Str::slug($referrer->code)).'.'.Str::lower(Str::random(6)).self::DOMAIN;
            $expires = now()->addHours($this->tempHours());

            $user = new User(['name' => $referrer->name, 'email' => $login, 'password' => $password]);
            $user->forceFill([
                'company_id' => $referrer->company_id, 'account_type' => 'referrer', 'is_active' => true,
                'must_change_password' => true, 'temp_password_expires_at' => $expires,
            ])->save();

            $this->withTeam((string) $referrer->company_id, fn () => $user->assignRole('Referring Doctor'));

            $account = new ReferrerPortalAccount([
                'referrer_id' => $referrer->getKey(), 'user_id' => $user->getKey(), 'must_change_password' => true,
                'temp_password_expires_at' => $expires, 'created_by' => $by?->getKey(),
            ]);
            $account->company_id = $referrer->company_id; // guarded: set explicitly so issuing works from any tenant context
            $account->save();

            return ['account' => $account, 'user' => $user, 'temp_password' => $password, 'login' => $this->loginCode($user)];
        });
    }

    /** A doctor who forgot the password gets a new one-time password; any open session ends. */
    public function resetPassword(ReferrerPortalAccount $account): string
    {
        $password = $this->newPassword();
        $expires = now()->addHours($this->tempHours());

        DB::transaction(function () use ($account, $password, $expires): void {
            $this->tenant()->withoutTenancy(function () use ($account, $password, $expires) {
                $user = User::query()->whereKey($account->user_id)->firstOrFail();
                $user->forceFill(['password' => $password, 'must_change_password' => true, 'temp_password_expires_at' => $expires, 'password_changed_at' => null])->save();
                $user->tokens()->delete();
                DB::table('sessions')->where('user_id', $user->getKey())->delete();
            });
            $account->forceFill([
                'must_change_password' => true, 'temp_password_expires_at' => $expires, 'failed_logins' => 0, 'locked_until' => null,
                'session_hash' => null, 'session_started_at' => null, 'session_seen_at' => null,
            ])->save();
        });

        return $password;
    }

    /** First sign-in (or a voluntary change) done: the doctor chose their own password. */
    public function completePasswordChange(ReferrerPortalAccount $account, string $newPassword): void
    {
        DB::transaction(function () use ($account, $newPassword): void {
            $this->tenant()->withoutTenancy(fn () => User::query()->whereKey($account->user_id)->firstOrFail()->forceFill([
                'password' => $newPassword, 'must_change_password' => false, 'temp_password_expires_at' => null, 'password_changed_at' => now(),
            ])->save());
            $account->forceFill(['must_change_password' => false, 'temp_password_expires_at' => null, 'failed_logins' => 0])->save();
        });
    }

    /** Switch the login on / off. Off signs the doctor out at the next request (the user row is deactivated too). */
    public function setActive(ReferrerPortalAccount $account, bool $active): void
    {
        DB::transaction(function () use ($account, $active): void {
            $account->forceFill(['is_active' => $active] + ($active ? [] : ['session_hash' => null, 'session_started_at' => null, 'session_seen_at' => null]))->save();
            $this->tenant()->withoutTenancy(function () use ($account, $active): void {
                User::query()->whereKey($account->user_id)->update(['is_active' => $active]);

                if (! $active) {
                    DB::table('sessions')->where('user_id', $account->user_id)->delete();
                }
            });
        });
    }

    public function usernameFrom(string $typed): string
    {
        $typed = Str::lower(trim($typed));

        return str_contains($typed, '@') ? $typed : $typed.self::DOMAIN;
    }

    public function loginCode(User $user): string
    {
        return Str::before((string) $user->email, '@');
    }

    public function temporaryPasswordExpired(ReferrerPortalAccount $account): bool
    {
        return $account->must_change_password && $account->temp_password_expires_at !== null && $account->temp_password_expires_at->isPast();
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // Lockout

    public function isLocked(ReferrerPortalAccount $account): bool
    {
        return $account->locked_until !== null && $account->locked_until->isFuture();
    }

    /** @return bool true when this miss locked the account */
    public function recordFailure(ReferrerPortalAccount $account): bool
    {
        $max = (int) config('lab.referrer_portal.max_failures', 5);
        $failures = $account->failed_logins + 1;

        if ($failures >= $max) {
            $this->tenant()->withoutTenancy(fn () => $account->forceFill(['failed_logins' => 0, 'locked_until' => now()->addMinutes((int) config('lab.referrer_portal.lock_minutes', 15))])->save());

            return true;
        }

        $this->tenant()->withoutTenancy(fn () => $account->forceFill(['failed_logins' => $failures])->save());

        return false;
    }

    public function unlock(ReferrerPortalAccount $account): void
    {
        $account->forceFill(['failed_logins' => 0, 'locked_until' => null])->save();
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // One active session per account

    /** Claim the account's single session slot; null when someone else holds it (active within the idle window). The returned token goes into the session. */
    public function claimSession(ReferrerPortalAccount $account): ?string
    {
        $token = Str::random(48);
        $idle = now()->subMinutes($this->idleMinutes());

        $won = $this->tenant()->withoutTenancy(fn () => DB::table('referrer_portal_accounts')->where('id', $account->getKey())
            ->where(fn ($q) => $q->whereNull('session_hash')->orWhere('session_seen_at', '<', $idle))
            ->update(['session_hash' => hash('sha256', $token), 'session_started_at' => now(), 'session_seen_at' => now(), 'failed_logins' => 0, 'locked_until' => null, 'last_login_at' => now(), 'updated_at' => now()]));

        return $won === 1 ? $token : null;
    }

    public function releaseSession(ReferrerPortalAccount|string $account): void
    {
        $id = $account instanceof ReferrerPortalAccount ? $account->getKey() : $account;
        $this->tenant()->withoutTenancy(fn () => DB::table('referrer_portal_accounts')->where('id', $id)->update(['session_hash' => null, 'session_started_at' => null, 'session_seen_at' => null, 'updated_at' => now()]));
    }

    /** 'ok' | 'released' (signed in elsewhere / released by staff) | 'idle' | 'disabled'. Touches last-seen at most once a minute. */
    public function checkSession(string $userId, ?string $token): string
    {
        $row = $this->tenant()->withoutTenancy(fn () => DB::table('referrer_portal_accounts')->where('user_id', $userId)->whereNull('deleted_at')->first(['id', 'is_active', 'session_hash', 'session_seen_at']));

        if ($row === null || ! $row->is_active) {
            return 'disabled';
        }

        if ($token === null || $row->session_hash === null || ! hash_equals($row->session_hash, hash('sha256', $token))) {
            return 'released';
        }

        $seen = Carbon::parse($row->session_seen_at);

        if ($seen->lt(now()->subMinutes($this->idleMinutes()))) {
            $this->releaseSession($row->id);

            return 'idle';
        }

        if ($seen->lt(now()->subSeconds(60))) {
            $this->tenant()->withoutTenancy(fn () => DB::table('referrer_portal_accounts')->where('id', $row->id)->update(['session_seen_at' => now()]));
        }

        return 'ok';
    }

    /** @return array<string, mixed> what the staff screen shows about a login (never a password) */
    public function state(Referrer $r, ?ReferrerPortalAccount $a): array
    {
        return [
            'referrer_id' => $r->getKey(), 'eligible' => in_array($r->kind, self::KINDS, true) && $r->is_active, 'has_account' => $a !== null, 'is_active' => $a?->is_active,
            'login' => $a === null ? null : Str::before((string) $this->tenant()->withoutTenancy(fn () => User::query()->whereKey($a->user_id)->value('email')), '@'),
            'must_change_password' => $a?->must_change_password, 'temp_password_expires_at' => $a?->temp_password_expires_at?->toIso8601String(),
            'temp_password_expired' => $a ? $this->temporaryPasswordExpired($a) : null, 'notify_email' => $a?->notify_email,
            'session_active' => $a?->session_seen_at !== null && $a->session_seen_at->gt(now()->subMinutes($this->idleMinutes())),
            'locked_until' => $a?->locked_until?->isFuture() ? $a->locked_until->toIso8601String() : null,
            'last_login_at' => $a?->last_login_at?->toIso8601String(), 'has_email' => filled($r->email),
        ];
    }

    private function newPassword(): string
    {
        // letters and digits only (read aloud / typed from a printed slip); Password::defaults() demands mixed case + a number on the next change
        return Str::password(14, symbols: false);
    }

    private function tempHours(): int
    {
        return (int) config('lab.referrer_portal.temp_password_hours', 168);
    }

    private function idleMinutes(): int
    {
        return (int) config('lab.referrer_portal.idle_minutes', 30);
    }

    private function tenant(): CurrentTenant
    {
        return app(CurrentTenant::class);
    }

    private function withTeam(string $companyId, \Closure $fn): mixed
    {
        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($companyId);

        try {
            return $fn();
        } finally {
            $registrar->setPermissionsTeamId($previous);
        }
    }
}
