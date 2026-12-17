<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Support\Rbac\DefaultRoles;
use Illuminate\Database\Seeder;

/** Creates every permission and (re)provisions the default roles for every existing company. */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        DefaultRoles::ensurePermissions();

        Company::query()->pluck('id')->each(fn (string $id) => DefaultRoles::provision($id));
    }
}
