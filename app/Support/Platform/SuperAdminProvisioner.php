<?php

namespace App\Support\Platform;

use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Str;

/** Creates or updates the platform super admin (a user with no company). Idempotent by e-mail; never logs the password. */
class SuperAdminProvisioner
{
    /** @return array{user: User, created: bool} */
    public function provision(string $name, string $email, string $password, bool $forceChange = false): array
    {
        return app(CurrentTenant::class)->withoutTenancy(function () use ($name, $email, $password, $forceChange) {
            $email = Str::lower(trim($email));
            $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();
            $created = $user === null;
            if ($created) {
                $user = new User(['name' => $name, 'email' => $email]);
            } elseif ($user->company_id !== null) {
                throw new \RuntimeException('That e-mail already belongs to a company user; choose another address.');
            }
            $user->password = $password;
            $user->forceFill([
                'company_id' => null, 'is_active' => true, 'email_verified_at' => $user->email_verified_at ?? now(),
                'must_change_password' => $forceChange, 'temp_password_expires_at' => null,
            ])->save();

            return ['user' => $user, 'created' => $created];
        });
    }
}
