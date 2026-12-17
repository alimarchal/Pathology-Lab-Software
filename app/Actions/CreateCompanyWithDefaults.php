<?php

namespace App\Actions;

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Rbac\DefaultRoles;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Onboards a new lab company in ONE transaction: company, main branch, owner user (with branch access)
 * and the default roles with the Owner role assigned. Nothing is left half-created if any step fails.
 */
class CreateCompanyWithDefaults
{
    /**
     * @param  array{name: string, slug?: string}&array<string, mixed>  $company
     * @param  array{owner_name: string, owner_email: string, owner_password: string}&array<string, mixed>  $owner
     * @param  array<string, mixed>  $branch
     * @return array{company: Company, branch: Branch, owner: User}
     */
    public function handle(array $company, array $owner, array $branch = []): array
    {
        return app(CurrentTenant::class)->withoutTenancy(fn () => DB::transaction(function () use ($company, $owner, $branch) {
            $company = Company::create($company + ['slug' => Str::slug($company['name'])]);

            $branch = $company->branches()->create($branch + [
                'code' => 'MAIN',
                'name' => 'Main Branch',
                'is_main' => true,
            ]);

            $user = new User([
                'name' => $owner['owner_name'],
                'email' => $owner['owner_email'],
                'password' => $owner['owner_password'],
                'phone' => $owner['owner_phone'] ?? null,
            ]);
            $user->forceFill([
                'company_id' => $company->id,
                'default_branch_id' => $branch->id,
                'is_active' => true,
                'email_verified_at' => now(),
            ])->save();
            $user->grantBranches([$branch->id]);

            DefaultRoles::provision($company->id);

            $registrar = app(PermissionRegistrar::class);
            $previous = $registrar->getPermissionsTeamId();
            $registrar->setPermissionsTeamId($company->id);
            try {
                $user->assignRole('Owner');
            } finally {
                $registrar->setPermissionsTeamId($previous);
            }

            return ['company' => $company, 'branch' => $branch, 'owner' => $user];
        }));
    }
}
