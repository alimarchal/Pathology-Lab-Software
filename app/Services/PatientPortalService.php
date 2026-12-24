<?php

namespace App\Services;

use App\Models\Party\Patient;
use App\Models\Party\PatientPortalAccount;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Patient-portal logins (addendum 19). A login is issued with a random temporary password that is printed on the patient's reports: it is kept
 * encrypted (app key) so a reprint shows the SAME password, and destroyed when the patient chooses an own one. With the lab setting
 * `portal.force_password_change` (off by default) it also expires (30 days) and an own password must be chosen at first sign-in. First sign-in
 * always needs a second check (date of birth or last 4 phone digits). An account holds ONE session at a time
 * (a second sign-in is refused until the first signs out, is released by staff, or has been idle for `lab.portal_idle_minutes`).
 * Portal users are ordinary `users` rows with account_type = 'patient' and the "Patient" role; PortalPatientScope limits every PHI model to their own patient.
 */
class PatientPortalService
{
    public const FORCE_KEY = 'portal.force_password_change';

    /** Does this lab make patients choose an own password at first sign-in? By explicit company id: the sign-in page has no tenant yet. */
    public function forcesChange(string $companyId): bool
    {
        $v = DB::table('settings')->where('company_id', $companyId)->where('key', self::FORCE_KEY)->whereNull('branch_id')->value('value');

        return (bool) ($v === null ? (config('lab.defaults') ?? [])[self::FORCE_KEY] ?? false : json_decode((string) $v, true));
    }

    /** Six digits: easy to read off the paper and to type on a phone. Guessing is stopped by the unguessable login code, the lock-out and the rate limit. */
    private function easyPassword(): string
    {
        do {
            $p = (string) random_int(100000, 999999);
        } while (count(array_unique(str_split($p))) < 3 || str_contains('0123456789876543210', $p));

        return $p;
    }

    /** @return array{account: PatientPortalAccount, user: User, temp_password: string} */
    public function issue(Patient $patient, ?User $by = null): array
    {
        return DB::transaction(function () use ($patient, $by) {
            if (PatientPortalAccount::query()->where('patient_id', $patient->getKey())->exists()) {
                throw new \DomainException('This patient already has a portal login; reset its password instead.');
            }

            $password = $this->easyPassword();
            $login = $this->loginFor($patient);

            $user = new User(['name' => $patient->name, 'email' => $login, 'password' => $password]);
            $user->forceFill(['company_id' => $patient->company_id, 'account_type' => 'patient', 'is_active' => true])->save();

            $registrar = app(PermissionRegistrar::class);
            $previous = $registrar->getPermissionsTeamId();
            $registrar->setPermissionsTeamId($patient->company_id);
            try {
                $user->assignRole('Patient');
            } finally {
                $registrar->setPermissionsTeamId($previous);
            }

            $account = PatientPortalAccount::create([
                'patient_id' => $patient->getKey(), 'user_id' => $user->getKey(), 'must_change_password' => true,
                'temp_password_expires_at' => now()->addHours((int) config('lab.portal_temp_password_hours', 720)), 'temp_password_enc' => $password,
                'created_by' => $by?->getKey(),
            ]);

            return ['account' => $account, 'user' => $user, 'temp_password' => $password];
        });
    }

    /** Give a patient who forgot the password a new one-time temporary password (same rules as at issue time). */
    public function resetPassword(PatientPortalAccount $account): string
    {
        $password = $this->easyPassword();

        DB::transaction(function () use ($account, $password): void {
            app(CurrentTenant::class)->withoutTenancy(fn () => User::query()->whereKey($account->user_id)->firstOrFail()->forceFill(['password' => $password])->save());
            $account->forceFill([
                'must_change_password' => true, 'temp_password_expires_at' => now()->addHours((int) config('lab.portal_temp_password_hours', 720)), 'temp_password_enc' => $password,
                'second_check_failures' => 0, 'locked_until' => null, 'session_hash' => null, 'session_started_at' => null, 'session_seen_at' => null,
            ])->save();
        });

        return $password;
    }

    /** First sign-in done: the patient chose their own password. */
    public function completePasswordChange(PatientPortalAccount $account, string $newPassword): void
    {
        DB::transaction(function () use ($account, $newPassword): void {
            app(CurrentTenant::class)->withoutTenancy(fn () => User::query()->whereKey($account->user_id)->firstOrFail()->forceFill(['password' => $newPassword])->save());
            $account->forceFill(['must_change_password' => false, 'temp_password_expires_at' => null, 'temp_password_enc' => null, 'second_check_failures' => 0])->save();
        });
    }

    public function temporaryPasswordExpired(PatientPortalAccount $account): bool
    {
        // without the "own password" rule a printed password keeps working, unless it had already run out and been destroyed
        return $account->must_change_password && $account->temp_password_expires_at !== null && $account->temp_password_expires_at->isPast()
            && ($account->temp_password_enc === null || $this->forcesChange((string) $account->company_id));
    }

    /** Portal usernames are unique across all labs (users.email is global); they are not real mailboxes. */
    private function loginFor(Patient $patient): string
    {
        return Str::lower(Str::slug($patient->mrn)).'.'.Str::lower(Str::random(6)).'@portal.invalid';
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // Printed credentials

    /** The user-visible login code: the part of the username before the (fake) portal domain. */
    public function loginCode(User $user): string
    {
        return Str::before((string) $user->email, '@');
    }

    /** What a patient types in the login box becomes the stored username (the code alone is enough). */
    public function usernameFrom(string $typed): string
    {
        $typed = Str::lower(trim($typed));

        return str_contains($typed, '@') ? $typed : $typed.'@portal.invalid';
    }

    /**
     * Make sure the patient has a login (reports print its credentials). Returns null when the patient's login was switched off by staff
     * (we never silently re-enable it).
     */
    public function ensureAccount(Patient $patient, ?User $by = null): ?PatientPortalAccount
    {
        $existing = PatientPortalAccount::query()->where('patient_id', $patient->getKey())->first();

        return $existing ?? $this->issue($patient, $by)['account'];
    }

    /**
     * The boxed "Online access" block of a printed report, or null when there is nothing to print (no login, or login disabled).
     *  state temp    : login + the printed password (same on every reprint; with `forced` until first sign-in / expiry)
     *  state own     : the patient chose their own password: "use your own password, reset at the counter", never a password
     *  state expired : the temporary password ran out and was destroyed: ask the counter for a new one
     *
     * @return array{state: string, url: string, login: string, password: ?string, expires_at: ?string, forced: bool}|null
     */
    public function printBlock(Patient|string $patient): ?array
    {
        $patientId = $patient instanceof Patient ? $patient->getKey() : $patient;
        $account = PatientPortalAccount::query()->where('patient_id', $patientId)->where('is_active', true)->first();

        if ($account === null) {
            return null;
        }

        $user = app(CurrentTenant::class)->withoutTenancy(fn () => User::query()->find($account->user_id));
        if ($user === null) {
            return null;
        }

        $base = ['url' => rtrim((string) config('app.url'), '/').'/portal/login', 'login' => $this->loginCode($user), 'password' => null, 'expires_at' => null, 'forced' => $this->forcesChange((string) $account->company_id)];

        if (! $account->must_change_password) {
            return ['state' => 'own'] + $base;
        }

        if ($account->temp_password_enc === null || $this->temporaryPasswordExpired($account)) {
            $this->destroyTemporaryPassword($account);

            return ['state' => 'expired'] + $base;
        }

        return ['state' => 'temp', 'password' => $account->temp_password_enc, 'expires_at' => $base['forced'] ? $account->temp_password_expires_at?->toDateString() : null] + $base;
    }

    /** Wipe the stored temporary password (used or expired). Idempotent. */
    public function destroyTemporaryPassword(PatientPortalAccount $account): void
    {
        if ($account->temp_password_enc !== null) {
            app(CurrentTenant::class)->withoutTenancy(fn () => $account->forceFill(['temp_password_enc' => null])->saveQuietly());
        }
    }

    /** Scheduled sweep: expired temporary passwords must not stay readable. @return int accounts cleaned */
    public function purgeExpiredTemporaryPasswords(): int
    {
        $default = (bool) ((config('lab.defaults') ?? [])[self::FORCE_KEY] ?? false);

        return app(CurrentTenant::class)->withoutTenancy(fn () => DB::table('patient_portal_accounts')->whereNotNull('temp_password_enc')->where('temp_password_expires_at', '<', now())
            // only where the lab lets printed passwords expire: the labs that said so, or, when that is the stock default, all but those that said no
            ->whereIn('company_id', DB::table('settings')->where('key', self::FORCE_KEY)->whereNull('branch_id')->where('value', $default ? 'false' : 'true')->select('company_id'), not: $default)->update(['temp_password_enc' => null, 'updated_at' => now()]));
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // First sign-in: second check + lockout

    /** Date of birth (Y-m-d, d/m/Y, d-m-Y) or the last 4 digits of the phone on file. */
    public function secondCheckPasses(Patient $patient, string $input): bool
    {
        $input = trim($input);
        $phone = preg_replace('/\D+/', '', (string) $patient->phone) ?? '';

        if (preg_match('/^\d{4}$/', $input) === 1) {
            return strlen($phone) >= 4 && hash_equals(substr($phone, -4), $input);
        }

        foreach (['!Y-m-d', '!d/m/Y', '!d-m-Y'] as $format) {
            $d = \DateTimeImmutable::createFromFormat($format, $input);
            if ($d !== false && $d->format(substr($format, 1)) === $input) {
                return $patient->dob !== null && $d->format('Y-m-d') === $patient->dob->toDateString();
            }
        }

        return false;
    }

    public function isLocked(PatientPortalAccount $account): bool
    {
        return $account->locked_until !== null && $account->locked_until->isFuture();
    }

    /** @return bool true when this miss locked the account */
    public function recordSecondCheckFailure(PatientPortalAccount $account): bool
    {
        $max = (int) config('lab.portal_second_check_max', 5);
        $failures = $account->second_check_failures + 1;

        // the sign-in request has no tenant context yet
        if ($failures >= $max) {
            app(CurrentTenant::class)->withoutTenancy(fn () => $account->forceFill(['second_check_failures' => 0, 'locked_until' => now()->addMinutes((int) config('lab.portal_lock_minutes', 15))])->save());

            return true;
        }

        app(CurrentTenant::class)->withoutTenancy(fn () => $account->forceFill(['second_check_failures' => $failures])->save());

        return false;
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // One active session per account

    /** Claim the account's single session slot; false when someone else holds it (active within the idle window). Returns the token to keep in the session. */
    public function claimSession(PatientPortalAccount $account): ?string
    {
        $token = Str::random(48);
        $idle = now()->subMinutes((int) config('lab.portal_idle_minutes', 15));

        $won = app(CurrentTenant::class)->withoutTenancy(fn () => DB::table('patient_portal_accounts')->where('id', $account->getKey())
            ->where(fn ($q) => $q->whereNull('session_hash')->orWhere('session_seen_at', '<', $idle))
            ->update(['session_hash' => hash('sha256', $token), 'session_started_at' => now(), 'session_seen_at' => now(), 'second_check_failures' => 0, 'locked_until' => null, 'last_login_at' => now(), 'updated_at' => now()]));

        return $won === 1 ? $token : null;
    }

    /** Sign-out, idle expiry or staff release: the slot is free again. */
    public function releaseSession(PatientPortalAccount|string $account): void
    {
        $id = $account instanceof PatientPortalAccount ? $account->getKey() : $account;
        app(CurrentTenant::class)->withoutTenancy(fn () => DB::table('patient_portal_accounts')->where('id', $id)->update(['session_hash' => null, 'session_started_at' => null, 'session_seen_at' => null, 'updated_at' => now()]));
    }

    /**
     * Does this request's session still own the account's slot? 'ok' | 'released' (signed in elsewhere / released by staff) | 'idle'. Touches the
     * last-seen time at most once a minute so the check costs one indexed read per request and a write per minute.
     */
    public function checkSession(string $userId, ?string $token): string
    {
        $row = app(CurrentTenant::class)->withoutTenancy(fn () => DB::table('patient_portal_accounts')->where('user_id', $userId)->whereNull('deleted_at')->first(['id', 'session_hash', 'session_seen_at']));

        if ($row === null) {
            return 'ok';
        }
        if ($token === null) {
            // not a session created by the portal sign-in (API-less test / admin tooling): fine unless somebody holds the slot right now
            return $row->session_hash === null ? 'ok' : 'released';
        }
        if ($row->session_hash === null || ! hash_equals($row->session_hash, hash('sha256', $token))) {
            return 'released';
        }

        $seen = Carbon::parse($row->session_seen_at);
        if ($seen->lt(now()->subMinutes((int) config('lab.portal_idle_minutes', 15)))) {
            $this->releaseSession($row->id);

            return 'idle';
        }
        if ($seen->lt(now()->subSeconds(60))) {
            app(CurrentTenant::class)->withoutTenancy(fn () => DB::table('patient_portal_accounts')->where('id', $row->id)->update(['session_seen_at' => now()]));
        }

        return 'ok';
    }
}
