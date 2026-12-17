<?php

namespace App\Support\Rbac;

use App\Models\Rbac\Permission;
use App\Models\Rbac\Role;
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
    public static function provision(string $companyId): void
    {
        self::ensurePermissions();

        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($companyId);

        try {
            foreach (PermissionCatalog::defaultRoles() as $name => $permissions) {
                $existing = Role::query()->where('company_id', $companyId)->where('name', $name)->where('guard_name', PermissionCatalog::GUARD)->first();

                // A role whose default CHANGED (see PermissionCatalog::RETIRED) is only re-synced while it still equals an older default;
                // a role an admin edited keeps exactly what they chose.
                if ($existing !== null && isset(PermissionCatalog::RETIRED[$name]) && ! self::isUntouched($existing, $name, $permissions)) {
                    continue;
                }

                $role = $existing ?? Role::findOrCreate($name, PermissionCatalog::GUARD);
                $role->syncPermissions($permissions);
            }
        } finally {
            $registrar->setPermissionsTeamId($previous);
            $registrar->forgetCachedPermissions();
        }
    }

    /**
     * Upgrade path for existing companies (run by the migration): only the roles whose stock set changed (PermissionCatalog::RETIRED)
     * are touched, and only while they still equal a stock set. Every other role, and every edited role, is left as it is.
     */
    public static function upgradeRetired(): void
    {
        self::ensurePermissions();

        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $defaults = PermissionCatalog::defaultRoles();

        try {
            foreach (Role::query()->whereIn('name', array_keys(PermissionCatalog::RETIRED))->where('guard_name', PermissionCatalog::GUARD)->pluck('id') as $id) {
                $role = Role::query()->findOrFail($id); // one model at a time: Spatie's sync would lazy-load on a collection member
                $registrar->setPermissionsTeamId($role->company_id);

                if (self::isUntouched($role, $role->name, $defaults[$role->name])) {
                    $role->syncPermissions($defaults[$role->name]);
                }
            }
        } finally {
            $registrar->setPermissionsTeamId($previous);
            $registrar->forgetCachedPermissions();
        }
    }

    /**
     * True when the role still holds exactly its stock permissions: either the current default or the previous default
     * (current + the permissions listed in PermissionCatalog::RETIRED). Permissions introduced together with the change
     * (PermissionCatalog::INTRODUCED) are ignored in the comparison because a company that has not been upgraded yet lacks them.
     *
     * @param  list<string>  $defaults
     */
    private static function isUntouched(Role $role, string $name, array $defaults): bool
    {
        $ignore = PermissionCatalog::INTRODUCED;
        $norm = function (array $list) use ($ignore): array {
            $list = array_values(array_diff(array_unique($list), $ignore));
            sort($list);

            return $list;
        };

        $current = $norm($role->permissions()->pluck('name')->all());

        return $current === $norm($defaults) || $current === $norm([...$defaults, ...PermissionCatalog::RETIRED[$name]]);
    }
}
