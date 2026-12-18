<?php

namespace App\Services\Access;

use App\Models\Rbac\Role;
use App\Models\User;
use App\Support\Access\NavBuilder;
use App\Support\Rbac\PermissionCatalog;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

/** Per-company roles: clone the defaults, rename, create custom ones, edit their permission checklist. */
class RoleService
{
    /** The Owner role must always hold everything (no lock-out); Patient is the portal login role. Neither is editable here. */
    public const LOCKED = ['Owner', 'Patient', 'Referring Doctor'];

    public function __construct(
        private readonly GrantGuard $guard,
        private readonly AccessAudit $audit,
        private readonly PermissionRegistrar $registrar,
        private readonly CurrentTenant $tenant,
    ) {}

    public function find(string $id): Role
    {
        return Role::query()->where('company_id', $this->tenant->companyId())->whereKey($id)->firstOrFail();
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $companyId = $this->tenant->companyId();
        $roles = Role::query()->where('company_id', $companyId)->orderBy('name')->get();
        $perms = DB::table('role_has_permissions as rhp')->join('permissions as p', 'p.id', '=', 'rhp.permission_id')
            ->whereIn('rhp.role_id', $roles->pluck('id'))->get(['rhp.role_id', 'p.name'])->groupBy('role_id');
        $users = DB::table('model_has_roles')->where('company_id', $companyId)->selectRaw('role_id, count(*) as n')->groupBy('role_id')->pluck('n', 'role_id');

        return $roles->map(fn (Role $r) => [
            'id' => $r->id, 'name' => $r->name, 'description' => $r->description, 'landing' => $r->landing ?? NavBuilder::ROLE_LANDING[$r->name] ?? null,
            'locked' => in_array($r->name, self::LOCKED, true), 'users_count' => (int) ($users[$r->id] ?? 0),
            'permissions' => ($perms[$r->id] ?? collect())->pluck('name')->sort()->values()->all(),
        ])->all();
    }

    /** @param  array{name: string, description?: ?string, landing?: ?string, permissions?: list<string>, clone_from?: ?string}  $data */
    public function create(User $actor, array $data): Role
    {
        $companyId = (string) $this->tenant->companyId();

        return DB::transaction(function () use ($actor, $data, $companyId) {
            $permissions = $data['permissions'] ?? [];
            $landing = $data['landing'] ?? null;
            $description = $data['description'] ?? null;

            if (! empty($data['clone_from'])) {
                $source = $this->find($data['clone_from']);

                if (in_array($source->name, ['Patient', 'Referring Doctor'], true)) {
                    throw ValidationException::withMessages(['clone_from' => 'The '.$source->name.' role cannot be cloned.']);
                }

                $permissions = $permissions !== [] ? $permissions : $this->permissionNames($source);
                $landing ??= $source->landing ?? NavBuilder::ROLE_LANDING[$source->name] ?? null;
                $description ??= $source->description;
            }

            $this->assertValid($permissions);
            $this->guard->assertCanGrant($actor, $permissions);

            $role = Role::create(['name' => $data['name'], 'guard_name' => PermissionCatalog::GUARD, 'company_id' => $companyId, 'landing' => $landing, 'description' => $description]);
            $this->inTeam($companyId, fn () => $role->syncPermissions($permissions));
            $this->audit->log('role_created', 'role', $role->id, null, ['name' => $role->name, 'permissions' => count($permissions), 'cloned_from' => $data['clone_from'] ?? null]);

            return $role;
        });
    }

    /** @param  array{name?: string, description?: ?string, landing?: ?string, permissions?: list<string>}  $data */
    public function update(User $actor, Role $role, array $data): Role
    {
        $this->assertEditable($role);
        $companyId = (string) $role->company_id;

        return DB::transaction(function () use ($actor, $role, $data, $companyId) {
            $old = ['name' => $role->name, 'landing' => $role->landing, 'description' => $role->description];

            if (isset($data['name']) && $data['name'] !== $role->name) {
                // keep the counter-first landing of a renamed default role
                $role->landing ??= NavBuilder::ROLE_LANDING[$role->name] ?? null;
                $role->name = $data['name'];
            }

            foreach (['description', 'landing'] as $field) {
                if (array_key_exists($field, $data)) {
                    $role->{$field} = $data[$field];
                }
            }

            $role->save();

            if (isset($data['permissions'])) {
                $this->assertValid($data['permissions']);
                // Only the permissions that change must be ones the actor may hand out; removing is always allowed.
                $added = array_diff($data['permissions'], $this->permissionNames($role));
                $this->guard->assertCanGrant($actor, array_values($added));
                $this->inTeam($companyId, fn () => $role->syncPermissions($data['permissions']));
            }

            $this->audit->log('role_updated', 'role', $role->id, $old, ['name' => $role->name, 'landing' => $role->landing, 'permissions_changed' => isset($data['permissions'])]);

            return $role;
        });
    }

    public function delete(Role $role): void
    {
        $this->assertEditable($role);

        if (DB::table('model_has_roles')->forCompany()->where('role_id', $role->id)->exists()) {
            throw ValidationException::withMessages(['role' => 'This role is still assigned to users. Move them to another role first.']);
        }

        DB::transaction(function () use ($role) {
            $this->audit->log('role_deleted', 'role', $role->id, ['name' => $role->name]);
            $role->delete();
        });
    }

    /** @return list<string> */
    public function permissionNames(Role $role): array
    {
        return DB::table('role_has_permissions as rhp')->join('permissions as p', 'p.id', '=', 'rhp.permission_id')->where('rhp.role_id', $role->id)->orderBy('p.name')->pluck('p.name')->all();
    }

    private function assertEditable(Role $role): void
    {
        if (in_array($role->name, self::LOCKED, true)) {
            throw ValidationException::withMessages(['role' => "The {$role->name} role is built in and cannot be changed. Clone it to make your own."]);
        }
    }

    /** @param  list<string>  $permissions */
    private function assertValid(array $permissions): void
    {
        $unknown = array_diff($permissions, PermissionCatalog::all());

        if ($unknown !== []) {
            throw ValidationException::withMessages(['permissions' => 'Unknown permission: '.implode(', ', $unknown)]);
        }
    }

    private function inTeam(string $companyId, \Closure $callback): mixed
    {
        $previous = $this->registrar->getPermissionsTeamId();
        $this->registrar->setPermissionsTeamId($companyId);

        try {
            return $callback();
        } finally {
            $this->registrar->setPermissionsTeamId($previous);
            $this->registrar->forgetCachedPermissions();
        }
    }
}
