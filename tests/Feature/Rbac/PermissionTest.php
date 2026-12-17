<?php

namespace Tests\Feature\Rbac;

use App\Actions\CreateCompanyWithDefaults;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Rbac\Role;
use App\Models\User;
use App\Support\Rbac\PermissionCatalog;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PermissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_company_with_defaults_builds_everything(): void
    {
        $lab = $this->createLab();

        $this->assertTrue($lab['branch']->is_main);
        $this->assertSame($lab['company']->id, $lab['owner']->company_id);
        $this->assertSame($lab['branch']->id, $lab['owner']->default_branch_id);
        $this->assertSame([$lab['branch']->id], $this->asSystem(fn () => $lab['owner']->branches()->pluck('branches.id')->all()));

        $roles = Role::where('company_id', $lab['company']->id)->pluck('name')->all();
        $this->assertEqualsCanonicalizing(array_keys(PermissionCatalog::defaultRoles()), $roles);

        app(PermissionRegistrar::class)->setPermissionsTeamId($lab['company']->id);
        $this->assertTrue($lab['owner']->fresh()->hasRole('Owner'));
        $this->assertTrue($lab['owner']->fresh()->can('invoices.void'));
    }

    public function test_create_company_is_all_or_nothing(): void
    {
        $existing = $this->createLab();

        try {
            // Duplicate owner e-mail makes the last-but-one step fail after the company and branch were inserted.
            app(CreateCompanyWithDefaults::class)->handle(
                ['name' => 'Broken Lab'],
                ['owner_name' => 'X', 'owner_email' => $existing['owner']->email, 'owner_password' => 'x'],
            );
            $this->fail('Expected a unique violation.');
        } catch (QueryException) {
            // expected
        }

        $this->assertSame(0, Company::withoutGlobalScopes()->where('name', 'Broken Lab')->count());
        $this->assertSame(1, Branch::withoutGlobalScopes()->count());
    }

    public function test_permissions_are_enforced_per_role(): void
    {
        $lab = $this->createLab();
        $receptionist = $this->staff($lab, 'Receptionist');
        $technician = $this->staff($lab, 'Technician');
        $pathologist = $this->staff($lab, 'Pathologist');

        app(PermissionRegistrar::class)->setPermissionsTeamId($lab['company']->id);

        $this->assertTrue($receptionist->can('orders.create'));
        $this->assertFalse($receptionist->can('results.enter'));
        $this->assertFalse($receptionist->can('invoices.void'));
        $this->assertTrue($technician->can('results.enter'));
        $this->assertFalse($technician->can('results.verify'));
        $this->assertTrue($pathologist->can('results.verify'));
        $this->assertTrue($pathologist->can('results.approve'));
        $this->assertFalse($pathologist->can('orders.create'));
    }

    public function test_roles_do_not_leak_between_companies(): void
    {
        $a = $this->createLab('A');
        $b = $this->createLab('B');
        $userOfA = $this->staff($a, 'Pathologist');

        // Same role *name* exists in both companies, but they are different rows.
        $this->assertNotSame(
            Role::where('company_id', $a['company']->id)->where('name', 'Pathologist')->value('id'),
            Role::where('company_id', $b['company']->id)->where('name', 'Pathologist')->value('id'),
        );

        // With company B's team active, A's user has none of A's roles.
        app(PermissionRegistrar::class)->setPermissionsTeamId($b['company']->id);
        $this->assertFalse($userOfA->unsetRelation('roles')->unsetRelation('permissions')->can('results.verify'));
    }

    public function test_http_routes_deny_users_without_the_permission(): void
    {
        $lab = $this->createLab();
        $receptionist = $this->staff($lab, 'Receptionist');
        $phlebotomist = $this->staff($lab, 'Phlebotomist');

        $this->actingAs($receptionist)->get('/patients')->assertOk();
        $this->actingAs($receptionist)->get('/results')->assertForbidden();
        $this->actingAs($phlebotomist)->get('/billing')->assertForbidden();
        $this->flushSession(); // a different user in the same test session would be logged out by AuthenticateSession (password hash differs)
        $this->actingAs($lab['owner'])->get('/billing')->assertOk();
    }

    public function test_every_catalog_permission_exists_after_seeding(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertSame(count(PermissionCatalog::all()), DB::table('permissions')->count());
        $this->assertContains('results.approve', PermissionCatalog::all());
    }

    public function test_seeder_provisions_existing_companies_idempotently(): void
    {
        $lab = $this->createLab();
        Role::where('company_id', $lab['company']->id)->where('name', 'Store Keeper')->delete();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertSame(count(PermissionCatalog::defaultRoles()), Role::where('company_id', $lab['company']->id)->count());
        $this->assertSame(1, User::where('id', $lab['owner']->id)->count());
    }
}
