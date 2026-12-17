<?php

namespace Database\Seeders;

use App\Actions\CreateCompanyWithDefaults;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Platform\BrandingProfile;
use App\Models\Rbac\Role;
use App\Models\User;
use App\Support\Rbac\PermissionCatalog;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

/**
 * QA scenario for a THROWAWAY database (local / testing only, never production):
 *
 *   MAIN company   "Meridian Diagnostics": 10 branches (own code, own numbering prefix, own letterhead), one company-wide Owner,
 *                  and per branch: branch lead (own branch only), receptionist, technician, pathologist, accountant, store keeper;
 *                  plus a receptionist on two branches (3 and 7) and a receptionist with a per-user permission deny.
 *   OUTSIDER       "Outsider Labs": 2 branches, an owner and a receptionist - must never see anything of the main company.
 *
 *   php artisan migrate:fresh && php artisan db:seed --class=Database\\Seeders\\MultiBranchScenarioSeeder
 *   (every login password is MultiBranchScenarioSeeder::PASSWORD, e-mails are printed as "role.<branch no>@main.scenario.test")
 *
 * The same builder is used by tests/Feature/MultiBranch/TenBranchScenarioTest.php through build().
 */
class MultiBranchScenarioSeeder extends Seeder
{
    public const PASSWORD = 'Scenario#2026-pass';

    public const BRANCH_COUNT = 10;

    public const CITIES = ['Lahore', 'Karachi', 'Islamabad', 'Faisalabad', 'Multan', 'Peshawar', 'Quetta', 'Sialkot', 'Gujranwala', 'Hyderabad'];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('The multi-branch scenario is for throwaway local/testing databases only.');
        }

        $s = $this->build();
        $this->command?->info(sprintf('Main company %s with %d branches, outsider company %s with %d branches. Password: %s',
            $s['main']['company']->name, count($s['main']['branches']), $s['outsider']['company']->name, count($s['outsider']['branches']), self::PASSWORD));
    }

    /**
     * @return array{main: array<string, mixed>, outsider: array<string, mixed>}
     */
    public function build(): array
    {
        return app(CurrentTenant::class)->withoutTenancy(fn () => [
            'main' => $this->company('Meridian Diagnostics', 'main', self::BRANCH_COUNT),
            'outsider' => $this->company('Outsider Labs', 'outsider', 2),
        ]);
    }

    /** @return array<string, mixed> */
    private function company(string $name, string $slug, int $branchCount): array
    {
        $made = app(CreateCompanyWithDefaults::class)->handle(
            ['name' => $name],
            ['owner_name' => "{$name} Owner", 'owner_email' => "owner@{$slug}.scenario.test", 'owner_password' => self::PASSWORD],
            ['code' => $this->code($slug, 1), 'name' => "{$name} - ".self::CITIES[0].' (head office)', 'numbering_prefix' => $this->prefix($slug, 1), 'city' => self::CITIES[0], 'phone' => '042-100001', 'address' => '1 Head Office Road'],
        );
        /** @var Company $company */
        $company = $made['company'];

        /** @var array<int, Branch> $branches */
        $branches = [1 => $made['branch']];
        for ($i = 2; $i <= $branchCount; $i++) {
            $branches[$i] = (new Branch)->forceFill([
                'company_id' => $company->id, 'code' => $this->code($slug, $i), 'name' => "{$name} - ".self::CITIES[$i - 1], 'is_main' => false, 'numbering_prefix' => $this->prefix($slug, $i),
                'city' => self::CITIES[$i - 1], 'phone' => sprintf('042-1%05d', $i), 'address' => "{$i} Branch Road, ".self::CITIES[$i - 1],
            ]);
            $branches[$i]->save();
        }
        $made['owner']->grantBranches(array_map(fn ($b) => $b->id, $branches));

        foreach ($branches as $i => $branch) {
            (new BrandingProfile)->forceFill([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'name' => "{$branch->code} letterhead", 'accent_color' => sprintf('#%02X%02X%02X', 20 + $i * 18, 90 + $i * 6, 160 - $i * 8),
                'header_blocks' => ['style' => 'classic', 'name' => "{$name} {$branch->city}", 'right' => ["Branch {$branch->code}", $branch->address, $branch->phone]],
                'footer_blocks' => ['center' => ["Collected and reported at the {$branch->city} branch"]],
            ])->save();
        }

        $this->ensureBranchLeadRole($company);
        $users = ['owner' => $made['owner']];

        foreach ($branches as $i => $branch) {
            foreach (['lead' => 'Branch Lead', 'rec' => 'Receptionist', 'tech' => 'Technician', 'path' => 'Pathologist', 'acct' => 'Accountant', 'store' => 'Store Keeper'] as $key => $role) {
                $users[$key][$i] = $this->user($company, $slug, "{$key}.{$i}", "{$name} {$role} {$i}", $role, [$branch]);
            }
        }

        if ($branchCount >= 7) {
            $users['multi'] = $this->user($company, $slug, 'multi.3-7', "{$name} Receptionist 3+7", 'Receptionist', [$branches[3], $branches[7]]);
            $users['denied'] = $this->user($company, $slug, 'denied.4', "{$name} Receptionist 4 (no invoices)", 'Receptionist', [$branches[4]]);
            $this->deny($company, $users['denied'], 'invoices.view');
        }

        return ['company' => $company, 'branches' => $branches, 'users' => $users];
    }

    /** "Branch Manager" minus the company-wide switches: manages one branch, sees nothing else. */
    private function ensureBranchLeadRole(Company $company): void
    {
        $reg = app(PermissionRegistrar::class);
        $reg->setPermissionsTeamId($company->id);
        $perms = Role::query()->where('company_id', $company->id)->where('name', 'Branch Manager')->firstOrFail()->permissions->pluck('name')->all();
        $role = Role::findOrCreate('Branch Lead', PermissionCatalog::GUARD);
        $role->syncPermissions(array_values(array_diff($perms, ['branches.view_all'])));
        $reg->setPermissionsTeamId(null);
    }

    /** @param  list<Branch>  $branches */
    private function user(Company $company, string $slug, string $handle, string $name, string $role, array $branches): User
    {
        $user = new User(['name' => $name, 'email' => "{$handle}@{$slug}.scenario.test", 'password' => self::PASSWORD]);
        $user->forceFill(['company_id' => $company->id, 'default_branch_id' => $branches[0]->id, 'is_active' => true, 'email_verified_at' => now()])->save();
        $user->grantBranches(array_map(fn ($b) => $b->id, $branches));

        $reg = app(PermissionRegistrar::class);
        $reg->setPermissionsTeamId($company->id);
        $user->assignRole($role);
        $reg->setPermissionsTeamId(null);

        return $user->unsetRelation('roles')->unsetRelation('permissions');
    }

    private function deny(Company $company, User $user, string $permission): void
    {
        DB::table('user_permission_denies')->insert([
            'id' => Str::uuid7()->toString(), 'company_id' => $company->id, 'user_id' => $user->id,
            'permission_id' => DB::table('permissions')->where('name', $permission)->value('id'),
        ]);
    }

    private function code(string $slug, int $i): string
    {
        return strtoupper($slug === 'main' ? sprintf('MB%02d', $i) : sprintf('OS%d', $i));
    }

    private function prefix(string $slug, int $i): string
    {
        return strtoupper($slug === 'main' ? sprintf('M%02d', $i) : sprintf('O%d', $i));
    }
}
