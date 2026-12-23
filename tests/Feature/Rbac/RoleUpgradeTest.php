<?php

namespace Tests\Feature\Rbac;

use App\Models\Rbac\Role;
use App\Support\Rbac\DefaultRoles;
use App\Support\Rbac\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Existing companies receive new permissions on untouched stock roles; customised roles are never overwritten. */
class RoleUpgradeTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> */
    private function perms(string $companyId, string $role): array
    {
        return DB::table('role_has_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')->join('roles as r', 'r.id', '=', 'rp.role_id')
            ->where('r.company_id', $companyId)->where('r.name', $role)->pluck('p.name')->all();
    }

    private function setRole(string $companyId, string $role, array $perms): void
    {
        $this->asSystem(function () use ($companyId, $role, $perms) {
            $registrar = app(PermissionRegistrar::class);
            $registrar->setPermissionsTeamId($companyId);
            Role::query()->where('company_id', $companyId)->where('name', $role)->firstOrFail()->syncPermissions($perms);
            $registrar->forgetCachedPermissions();
        });
    }

    /** What a company provisioned before ai / appointments / accounting / transfers existed holds. */
    private function legacy(string $role): array
    {
        return array_values(array_diff(PermissionCatalog::defaultRoles()[$role], PermissionCatalog::INTRODUCED));
    }

    public function test_untouched_roles_gain_the_new_permissions_and_customised_roles_do_not(): void
    {
        $a = $this->createLab('Old Lab A')['company']->id;
        $b = $this->createLab('Old Lab B')['company']->id;
        $stock = PermissionCatalog::defaultRoles();

        foreach ([$a, $b] as $cid) {
            foreach (['Receptionist', 'Technician', 'Pathologist', 'Owner', 'Accountant'] as $role) {
                $this->setRole($cid, $role, $this->legacy($role));
            }
        }
        // company B's admin removed one stock permission from Receptionist and added another to Technician
        $this->setRole($b, 'Receptionist', array_values(array_diff($this->legacy('Receptionist'), ['orders.cancel'])));
        $this->setRole($b, 'Technician', [...$this->legacy('Technician'), 'patients.delete']);

        $this->asSystem(fn () => $this->artisan('lab:upgrade-roles --dry-run')->assertSuccessful());
        $this->assertNotContains('appointments.create', $this->perms($a, 'Receptionist'), 'dry run changes nothing');

        $this->asSystem(fn () => DefaultRoles::upgradeExisting());

        // company A: everything the stock role now has
        foreach (['Receptionist', 'Technician', 'Pathologist', 'Owner', 'Accountant'] as $role) {
            $this->assertEqualsCanonicalizing($stock[$role], $this->perms($a, $role), "A / {$role} reaches its stock set");
        }
        $this->assertContains('appointments.create', $this->perms($a, 'Receptionist'));
        $this->assertContains('samples.receive_transfer', $this->perms($a, 'Technician'));
        $this->assertContains('ai.review', $this->perms($a, 'Pathologist'));
        $this->assertContains('accounting.journal_post', $this->perms($a, 'Accountant'));

        // company B: customised roles are exactly as the admin left them
        $this->assertEqualsCanonicalizing(array_values(array_diff($this->legacy('Receptionist'), ['orders.cancel'])), $this->perms($b, 'Receptionist'));
        $this->assertEqualsCanonicalizing([...$this->legacy('Technician'), 'patients.delete'], $this->perms($b, 'Technician'));
        // ...but its untouched roles are upgraded
        $this->assertEqualsCanonicalizing($stock['Pathologist'], $this->perms($b, 'Pathologist'));
    }

    public function test_upgrade_is_additive_and_keeps_extra_introduced_permissions_an_admin_granted(): void
    {
        $cid = $this->createLab('Extra Lab')['company']->id;
        $this->setRole($cid, 'Receptionist', [...$this->legacy('Receptionist'), 'accounting.view']);

        $this->asSystem(fn () => DefaultRoles::upgradeExisting());
        $have = $this->perms($cid, 'Receptionist');
        $this->assertContains('accounting.view', $have, 'a hand-granted permission is never revoked');
        $this->assertContains('appointments.view', $have);
    }

    public function test_missing_new_stock_roles_are_created_and_a_deleted_old_one_is_not_resurrected_by_the_migration(): void
    {
        $cid = $this->createLab('Roles Lab')['company']->id;
        $this->asSystem(function () use ($cid) {
            Role::query()->where('company_id', $cid)->whereIn('name', ['Radiologist', 'Verifier', 'Technician'])->get()->each(fn ($r) => $r->delete());
        });

        $report = $this->asSystem(fn () => DefaultRoles::upgradeExisting());
        $this->assertEqualsCanonicalizing(['Radiologist', 'Verifier'], array_column(array_filter($report['created'], fn ($c) => $c['company_id'] === $cid), 'role'));
        $this->assertSame(0, DB::table('roles')->where('company_id', $cid)->where('name', 'Technician')->count(), 'an admin-deleted old role stays deleted');
        $this->assertNotEmpty($this->perms($cid, 'Radiologist'));
        $this->assertContains('results.verify', $this->perms($cid, 'Verifier'));
        $this->assertNotContains('results.approve', $this->perms($cid, 'Verifier'));

        // provision() (new company / seeder) recreates every stock role
        $this->asSystem(fn () => DefaultRoles::provision($cid));
        $this->assertSame(1, DB::table('roles')->where('company_id', $cid)->where('name', 'Technician')->count());
    }

    public function test_provision_never_overwrites_a_customised_role_and_upgrade_never_crosses_companies(): void
    {
        $a = $this->createLab('Iso A')['company']->id;
        $b = $this->createLab('Iso B')['company']->id;
        $this->setRole($a, 'Receptionist', ['patients.view']);
        $this->setRole($b, 'Receptionist', $this->legacy('Receptionist'));

        $this->asSystem(fn () => DefaultRoles::provision($a));
        $this->assertSame(['patients.view'], $this->perms($a, 'Receptionist'));
        $this->assertNotContains('appointments.create', $this->perms($b, 'Receptionist'), 'provisioning company A did not touch company B');

        $this->asSystem(fn () => DefaultRoles::upgradeExisting($b));
        $this->assertContains('appointments.create', $this->perms($b, 'Receptionist'));
        $this->assertSame(['patients.view'], $this->perms($a, 'Receptionist'));
    }
}
