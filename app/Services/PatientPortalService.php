<?php

namespace App\Services;

use App\Models\Party\Patient;
use App\Models\Party\PatientPortalAccount;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Patient-portal logins. Staff issue a login with a one-time temporary password (shown once, never stored in clear);
 * the patient must change it at first sign-in and the temporary password expires. Portal users are ordinary `users` rows with
 * account_type = 'patient' and the "Patient" role; PortalPatientScope limits every PHI model to their own patient.
 */
class PatientPortalService
{
    /** @return array{account: PatientPortalAccount, user: User, temp_password: string} */
    public function issue(Patient $patient, ?User $by = null): array
    {
        return DB::transaction(function () use ($patient, $by) {
            if (PatientPortalAccount::query()->where('patient_id', $patient->getKey())->exists()) {
                throw new \DomainException('This patient already has a portal login; reset its password instead.');
            }

            $password = Str::password(12, symbols: false);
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
                'temp_password_expires_at' => now()->addHours((int) config('lab.portal_temp_password_hours', 72)),
                'created_by' => $by?->getKey(),
            ]);

            return ['account' => $account, 'user' => $user, 'temp_password' => $password];
        });
    }

    /** Give a patient who forgot the password a new one-time temporary password (same rules as at issue time). */
    public function resetPassword(PatientPortalAccount $account): string
    {
        $password = Str::password(12, symbols: false);

        DB::transaction(function () use ($account, $password): void {
            app(CurrentTenant::class)->withoutTenancy(fn () => User::query()->whereKey($account->user_id)->firstOrFail()->forceFill(['password' => $password])->save());
            $account->forceFill([
                'must_change_password' => true,
                'temp_password_expires_at' => now()->addHours((int) config('lab.portal_temp_password_hours', 72)),
            ])->save();
        });

        return $password;
    }

    /** First sign-in done: the patient chose their own password. */
    public function completePasswordChange(PatientPortalAccount $account, string $newPassword): void
    {
        DB::transaction(function () use ($account, $newPassword): void {
            app(CurrentTenant::class)->withoutTenancy(fn () => User::query()->whereKey($account->user_id)->firstOrFail()->forceFill(['password' => $newPassword])->save());
            $account->forceFill(['must_change_password' => false, 'temp_password_expires_at' => null])->save();
        });
    }

    public function temporaryPasswordExpired(PatientPortalAccount $account): bool
    {
        return $account->must_change_password && $account->temp_password_expires_at !== null && $account->temp_password_expires_at->isPast();
    }

    /** Portal usernames are unique across all labs (users.email is global); they are not real mailboxes. */
    private function loginFor(Patient $patient): string
    {
        return Str::lower(Str::slug($patient->mrn)).'.'.Str::lower(Str::random(6)).'@portal.invalid';
    }
}
