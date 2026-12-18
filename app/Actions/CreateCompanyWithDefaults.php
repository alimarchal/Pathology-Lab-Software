<?php

namespace App\Actions;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Platform\BrandingProfile;
use App\Models\User;
use App\Services\Accounting\AccountingProvisioner;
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
     * @param  bool  $provisionAccounting  seed the chart of accounts, role mapping and current accounting period (default); only tests that need a bare company turn it off
     * @return array{company: Company, branch: Branch, owner: User}
     */
    public function handle(array $company, array $owner, array $branch = [], bool $provisionAccounting = true): array
    {
        return DB::transaction(function () use ($company, $owner, $branch, $provisionAccounting) {
            $made = app(CurrentTenant::class)->withoutTenancy(fn () => $this->create($company, $owner, $branch));

            // A fresh lab must already be on the books: without a chart the auto-poster skips the company silently. Runs as the new
            // company (not in the system bypass) and in the same transaction, so a failure leaves nothing half-created.
            if ($provisionAccounting) {
                app(AccountingProvisioner::class)->provision($made['company']->id);
            }

            return $made;
        });
    }

    /** @return array{company: Company, branch: Branch, owner: User} */
    private function create(array $company, array $owner, array $branch): array
    {
        return (function () use ($company, $owner, $branch) {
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

            DefaultRoles::ensurePermissions(); // global permission rows: a bare database has none until something creates them
            DefaultRoles::provision($company->id);

            // Sensible print + money defaults; both are editable by the lab afterwards.
            (new BrandingProfile)->forceFill([
                'company_id' => $company->id, 'name' => $company->name.' (default)',
                'header_blocks' => ['left' => [$company->name], 'right' => array_values(array_filter([$branch->phone, $branch->address]))],
                'footer_blocks' => ['center' => ['This report is electronically generated and valid without a signature unless stated otherwise.']],
            ])->save();
            DB::table('settings')->insert(['id' => Str::uuid7()->toString(), 'company_id' => $company->id, 'group' => 'commission', 'key' => 'commission.basis', 'value' => json_encode('net')]);

            $registrar = app(PermissionRegistrar::class);
            $previous = $registrar->getPermissionsTeamId();
            $registrar->setPermissionsTeamId($company->id);
            try {
                $user->assignRole('Owner');
            } finally {
                $registrar->setPermissionsTeamId($previous);
            }

            return ['company' => $company, 'branch' => $branch, 'owner' => $user];
        })();
    }
}
