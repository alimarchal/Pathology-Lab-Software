<?php

namespace Tests;

use App\Actions\CreateCompanyWithDefaults;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Spatie\Permission\PermissionRegistrar;

abstract class TestCase extends BaseTestCase
{
    /**
     * Onboard a company the way production does (company + main branch + owner + roles).
     *
     * @return array{company: Company, branch: Branch, owner: User}
     */
    protected function createLab(string $name = 'Alpha Lab'): array
    {
        static $n = 0;
        $n++;

        return app(CreateCompanyWithDefaults::class)->handle(
            ['name' => $name.' '.$n],
            ['owner_name' => "Owner {$n}", 'owner_email' => "owner{$n}@lab{$n}.test", 'owner_password' => 'secret-password'],
        );
    }

    /** A staff member of the lab with one of the default roles and access to the given branch. */
    protected function staff(array $lab, string $role, ?Branch $branch = null): User
    {
        $branch ??= $lab['branch'];
        $user = User::factory()->forCompany($lab['company'], $branch)->create();

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($lab['company']->id);
        $user->assignRole($role);
        $registrar->setPermissionsTeamId(null);
        $user->unsetRelation('roles')->unsetRelation('permissions');

        return $user;
    }
}
