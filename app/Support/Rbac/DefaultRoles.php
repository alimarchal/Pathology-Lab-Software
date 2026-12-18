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

    /**
     * Create the default roles of one company (team = company id) and bring untouched ones up to date. Safe to re-run: a role an admin
     * customised is never overwritten (see upgradeExisting for what "untouched" means).
     */
    public static function provision(string $companyId): void
    {
        self::upgradeExisting($companyId, createMissing: true);
    }

    /** Kept for the earlier migration; same rules as upgradeExisting for every company. */
    public static function upgradeRetired(): void
    {
        self::upgradeExisting(null, createMissing: false);
    }

    /**
     * Upgrade path for EXISTING companies (migration, seeder, `lab:upgrade-roles`). A stock role is "untouched" while it holds exactly its stock
     * permissions, ignoring the permissions introduced after the first release (PermissionCatalog::INTRODUCED) and the retired ones
     * (PermissionCatalog::RETIRED). Untouched roles only GAIN the missing stock permissions (and lose retired ones); nothing else is ever revoked.
     * A role that differs in any other way is customised and is left exactly as its admin set it; it shows up in the returned report.
     * Stock roles that are new since the first release (ADDED_ROLES) are created when a company lacks them; with $createMissing every stock role is.
     *
     * @return array{upgraded: list<array<string, mixed>>, customised: list<array<string, mixed>>, created: list<array<string, mixed>>}
     */
    public static function upgradeExisting(?string $companyId = null, bool $createMissing = false, bool $dryRun = false): array
    {
        if (! $dryRun) {
            self::ensurePermissions();
        }

        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $defaults = PermissionCatalog::defaultRoles();
        $report = ['upgraded' => [], 'customised' => [], 'created' => []];

        $companies = $companyId !== null ? [$companyId] : Role::query()->where('guard_name', PermissionCatalog::GUARD)->distinct()->pluck('company_id')->filter()->all();

        try {
            foreach ($companies as $cid) {
                $registrar->setPermissionsTeamId($cid);

                foreach ($defaults as $name => $stock) {
                    $role = Role::query()->where('company_id', $cid)->where('name', $name)->where('guard_name', PermissionCatalog::GUARD)->first();

                    if ($role === null) {
                        if ($createMissing || in_array($name, PermissionCatalog::ADDED_ROLES, true)) {
                            $report['created'][] = ['company_id' => $cid, 'role' => $name, 'permissions' => count($stock)];
                            if (! $dryRun) {
                                Role::findOrCreate($name, PermissionCatalog::GUARD)->syncPermissions($stock);
                            }
                        }

                        continue;
                    }

                    $have = $role->permissions()->pluck('name')->all();
                    if (! self::isUntouched($have, $name, $stock)) {
                        $report['customised'][] = ['company_id' => $cid, 'role' => $name, 'missing' => array_values(array_diff($stock, $have))];

                        continue;
                    }

                    $add = array_values(array_diff($stock, $have));
                    $remove = array_values(array_diff(array_intersect($have, PermissionCatalog::RETIRED[$name] ?? []), $stock));
                    if ($add === [] && $remove === []) {
                        continue;
                    }
                    $report['upgraded'][] = ['company_id' => $cid, 'role' => $name, 'added' => $add, 'removed' => $remove];
                    if (! $dryRun) {
                        $add === [] || $role->givePermissionTo($add);
                        $remove === [] || $role->revokePermissionTo($remove);
                    }
                }
            }
        } finally {
            $registrar->setPermissionsTeamId($previous);
            $registrar->forgetCachedPermissions();
        }

        return $report;
    }

    /**
     * True when the permissions still equal the stock set (current default, or the previous default = current + RETIRED), ignoring the
     * permissions introduced after the first release: a company that has not been upgraded yet lacks them, and an admin may have added them by hand.
     *
     * @param  list<string>  $have
     * @param  list<string>  $defaults
     */
    private static function isUntouched(array $have, string $name, array $defaults): bool
    {
        $ignore = PermissionCatalog::INTRODUCED;
        $norm = function (array $list) use ($ignore): array {
            $list = array_values(array_diff(array_unique($list), $ignore));
            sort($list);

            return $list;
        };

        $current = $norm($have);

        return $current === $norm($defaults) || $current === $norm([...$defaults, ...(PermissionCatalog::RETIRED[$name] ?? [])]);
    }
}
