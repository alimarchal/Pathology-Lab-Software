<?php

namespace App\Services\Access;

use App\Models\User;
use App\Services\PatientPortalService;
use Illuminate\Support\Facades\DB;

/** Is a (temporary) password change pending for this account, and has the temporary password expired? Works for staff and patient logins. */
class PasswordState
{
    /** @return array{expired: bool}|null null = nothing pending */
    public function pending(User $user): ?array
    {
        if ($user->isPortalUser()) {
            $account = DB::table('patient_portal_accounts')->forCompany((string) $user->company_id)->where('user_id', $user->getKey())->whereNull('deleted_at')->first(['must_change_password', 'temp_password_expires_at']);

            if ($account === null || ! $account->must_change_password || ! app(PatientPortalService::class)->forcesChange((string) $user->company_id)) {
                return null;
            }

            return ['expired' => $account->temp_password_expires_at !== null && now()->greaterThan($account->temp_password_expires_at)];
        }

        if (! $user->must_change_password) {
            return null;
        }

        return ['expired' => $user->temp_password_expires_at !== null && $user->temp_password_expires_at->isPast()];
    }
}
