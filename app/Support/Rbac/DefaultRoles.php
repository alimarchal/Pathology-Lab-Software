<?php

namespace App\Support\Rbac;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class DefaultRoles
{
    /** Permissions are global rows; create any that are missing. */
    public static function ensurePermissions(): void
    {
        foreach (PermissionCatalog::all() as $name) {
            Permission::findOrCreate($name, PermissionCatalog::GUARD);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** Create/refresh the default roles of one company (team = company id). Safe to re-run. */
    public static function provision(int $companyId): void
    {
        self::ensurePermissions();

        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($companyId);

        try {
            foreach (PermissionCatalog::defaultRoles() as $name => $permissions) {
                $role = Role::findOrCreate($name, PermissionCatalog::GUARD);
                $role->syncPermissions($permissions);
            }
        } finally {
            $registrar->setPermissionsTeamId($previous);
            $registrar->forgetCachedPermissions();
        }
    }
}
