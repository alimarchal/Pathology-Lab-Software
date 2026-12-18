<?php

namespace App\Services\Access;

use App\Models\User;
use App\Services\Insurance\InsuranceSettings;
use App\Support\Access\Features;
use App\Support\Access\ModuleCatalog;
use App\Support\Rbac\PermissionCatalog;
use Illuminate\Support\Facades\DB;

/**
 * The one place that answers "what may this user do, and why?". It reads the database directly (no Spatie relation caching, no
 * lazy loading) and combines: role permissions + direct grants, minus per-user DENIES, minus modules the company's plan does not
 * include. User::hasPermissionTo() asks isBlocked() for every check, so Gate/can()/middleware all honour denies and plan limits.
 */
class EffectivePermissions
{
    /** @var array<string, array{denied: array<string, ?string>, modules: ?list<string>, features_off: list<string>}> per-user memo, flushed on every change */
    private array $memo = [];

    public function flush(?User $user = null): void
    {
        if ($user === null) {
            $this->memo = [];

            return;
        }

        unset($this->memo[$user->getKey()]);
    }

    /** True when a deny row or the plan blocks this permission for this user (platform admins are never blocked here). */
    public function isBlocked(User $user, string $permission): bool
    {
        if ($user->company_id === null) {
            return false;
        }

        $state = $this->state($user);

        return array_key_exists($permission, $state['denied']) || $this->offByCompany($permission, $state);
    }

    /** True when the permission belongs to a module this user's company does not use (plan or switch), so it is inert whoever holds it. */
    public function moduleOff(User $user, string $permission): bool
    {
        return $user->company_id !== null && $this->offByCompany($permission, $this->state($user));
    }

    /** @return list<string> sorted permission names the user really has */
    public function names(User $user): array
    {
        if ($user->company_id === null) {
            return [];
        }

        $granted = array_keys($this->grants($user));
        $state = $this->state($user);

        $names = array_values(array_filter($granted, fn (string $p) => ! array_key_exists($p, $state['denied']) && ! $this->offByCompany($p, $state)));
        sort($names);

        return $names;
    }

    /**
     * Grants before denies: permission => ['roles' => [role names], 'direct' => bool].
     *
     * @return array<string, array{roles: list<string>, direct: bool}>
     */
    public function grants(User $user): array
    {
        $out = [];
        $type = $user->getMorphClass();

        $viaRoles = DB::table('model_has_roles as mhr')
            ->join('roles as r', fn ($j) => $j->on('r.id', '=', 'mhr.role_id')->on('r.company_id', '=', 'mhr.company_id'))
            ->join('role_has_permissions as rhp', 'rhp.role_id', '=', 'r.id')
            ->join('permissions as p', 'p.id', '=', 'rhp.permission_id')
            ->where('mhr.model_id', $user->getKey())->where('mhr.model_type', $type)->where('mhr.company_id', $user->company_id)
            ->get(['r.name as role', 'p.name as permission']);

        foreach ($viaRoles as $row) {
            $out[$row->permission]['roles'][] = $row->role;
            $out[$row->permission]['direct'] ??= false;
        }

        $direct = DB::table('model_has_permissions as mhp')->join('permissions as p', 'p.id', '=', 'mhp.permission_id')
            ->where('mhp.model_id', $user->getKey())->where('mhp.model_type', $type)->where('mhp.company_id', $user->company_id)
            ->pluck('p.name');

        foreach ($direct as $name) {
            $out[$name]['roles'] ??= [];
            $out[$name]['direct'] = true;
        }

        return array_map(fn ($g) => ['roles' => array_values(array_unique($g['roles'] ?? [])), 'direct' => $g['direct'] ?? false], $out);
    }

    /**
     * "Why can / can't this user do X?" in one structure the UI renders as a sentence plus the contributing sources.
     *
     * @return array<string, mixed>
     */
    public function explain(User $user, string $permission, ?array $allGrants = null): array
    {
        $grants = ($allGrants ?? $this->grants($user))[$permission] ?? ['roles' => [], 'direct' => false];
        $state = $this->state($user);
        $denied = array_key_exists($permission, $state['denied']);
        $moduleOn = ! $this->offByCompany($permission, $state);
        $granted = $grants['roles'] !== [] || $grants['direct'];
        $allowed = $granted && ! $denied && $moduleOn;

        $summary = match (true) {
            ! in_array($permission, PermissionCatalog::all(), true) => 'Unknown permission.',
            $denied => 'Explicitly denied for this user'.($state['denied'][$permission] ? ': '.$state['denied'][$permission] : '').'.',
            ! $moduleOn && ! ModuleCatalog::permissionEnabled($permission, $state['modules']) => 'The company plan does not include the "'.ModuleCatalog::moduleOf($permission).'" module.',
            ! $moduleOn => 'The owner switched this feature off (Settings > Features).',
            ! $granted => 'No role and no direct grant gives this permission.',
            $grants['roles'] !== [] && $grants['direct'] => 'Granted by role '.implode(', ', $grants['roles']).' and by a direct grant.',
            $grants['roles'] !== [] => 'Granted by role '.implode(', ', $grants['roles']).'.',
            default => 'Granted directly to this user.',
        };

        return [
            'permission' => $permission, 'allowed' => $allowed, 'granted' => $granted,
            'via_roles' => $grants['roles'], 'direct_grant' => $grants['direct'],
            'denied' => $denied, 'deny_reason' => $state['denied'][$permission] ?? null,
            'module' => ModuleCatalog::moduleOf($permission), 'module_enabled' => $moduleOn,
            'summary' => $summary,
        ];
    }

    /**
     * Full matrix grouped by permission group, for the "effective permissions" screen.
     *
     * @return list<array{group: string, module: ?string, permissions: list<array<string, mixed>>}>
     */
    public function matrix(User $user): array
    {
        $groups = [];
        $all = $this->grants($user);

        foreach (PermissionCatalog::MODULES as $group => $actions) {
            $rows = [];

            foreach ($actions as $action) {
                $rows[] = $this->explain($user, "{$group}.{$action}", $all);
            }

            $groups[] = ['group' => $group, 'module' => ModuleCatalog::moduleOf("{$group}.x"), 'permissions' => $rows];
        }

        return $groups;
    }

    /** The company switched this permission's module (plan, insurance switch) or feature (Settings > Features) off. @param array{modules: ?list<string>, features_off: list<string>} $state */
    private function offByCompany(string $permission, array $state): bool
    {
        return ! ModuleCatalog::permissionEnabled($permission, $state['modules']) || Features::permissionOff($permission, $state['features_off']);
    }

    /** @return array{denied: array<string, ?string>, modules: ?list<string>, features_off: list<string>} */
    private function state(User $user): array
    {
        // the plan's module list, the optional Insurance switch and the owner's switched-off features come from ONE query (InsuranceSettings::stateFor)
        return $this->memo[$user->getKey()] ??= InsuranceSettings::stateFor($user->company_id) + [
            'denied' => DB::table('user_permission_denies as d')->join('permissions as p', 'p.id', '=', 'd.permission_id')
                ->where('d.user_id', $user->getKey())->where('d.company_id', $user->company_id)
                ->pluck('d.reason', 'p.name')->all(),
        ];
    }
}
