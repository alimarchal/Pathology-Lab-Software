<?php

namespace App\Services\Access;

use App\Models\Rbac\Permission;
use App\Models\Rbac\Role;
use App\Models\User;
use App\Support\Rbac\PermissionCatalog;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

/** Everything the company admin does to a user. Each method is one transaction and writes an audit row. */
class UserAccessService
{
    public function __construct(
        private readonly PlanLimits $limits,
        private readonly GrantGuard $guard,
        private readonly AccessAudit $audit,
        private readonly EffectivePermissions $effective,
        private readonly PermissionRegistrar $registrar,
        private readonly CurrentTenant $tenant,
    ) {}

    /**
     * @param  array{name: string, email: string, phone?: ?string, role_ids: list<string>, branch_ids: list<string>, default_branch_id?: ?string, discount_limit_percent?: ?numeric, cash_shift_rule?: ?string}  $data
     * @return array{user: User, temp_password: string}
     */
    public function create(User $actor, array $data): array
    {
        $companyId = (string) $this->tenant->companyId();

        return DB::transaction(function () use ($actor, $data, $companyId) {
            $this->limits->assertCanAddUser($companyId);
            $roles = $this->rolesFor($actor, $companyId, $data['role_ids']);
            $branchIds = $this->branchesFor($companyId, $data['branch_ids']);
            $default = $data['default_branch_id'] ?? $branchIds[0] ?? null;

            if ($default !== null && ! in_array($default, $branchIds, true)) {
                throw ValidationException::withMessages(['default_branch_id' => 'The default branch must be one of the user\'s branches.']);
            }

            $temp = $this->temporaryPassword();
            $user = new User(['name' => $data['name'], 'email' => Str::lower(trim($data['email'])), 'phone' => $data['phone'] ?? null, 'password' => $temp]);
            $user->forceFill([
                'company_id' => $companyId, 'default_branch_id' => $default, 'is_active' => true, 'email_verified_at' => now(),
                'discount_limit_percent' => $data['discount_limit_percent'] ?? null, 'cash_shift_rule' => $data['cash_shift_rule'] ?? 'optional',
                'must_change_password' => true, 'temp_password_expires_at' => now()->addHours((int) config('access.password.temp_password_hours')),
            ])->save();

            $user->grantBranches($branchIds);
            $this->inTeam($companyId, fn () => $user->syncRoles($roles));
            $this->audit->log('user_created', $user->getMorphClass(), $user->id, null, ['roles' => $roles->pluck('name')->all(), 'branches' => $branchIds]);

            return ['user' => $user, 'temp_password' => $temp];
        });
    }

    /** @param  array<string, mixed>  $data  name, email, phone, default_branch_id, discount_limit_percent, cash_shift_rule (only present keys change) */
    public function update(User $actor, User $user, array $data): User
    {
        $this->assertMayManage($actor, $user);

        return DB::transaction(function () use ($user, $data) {
            if (array_key_exists('default_branch_id', $data) && $data['default_branch_id'] !== null) {
                $mine = $user->branches()->pluck('branches.id')->all();

                if (! in_array($data['default_branch_id'], $mine, true)) {
                    throw ValidationException::withMessages(['default_branch_id' => 'The default branch must be one of the user\'s branches.']);
                }
            }

            $plain = array_intersect_key($data, array_flip(['name', 'email', 'phone']));
            if (isset($plain['email'])) {
                $plain['email'] = Str::lower(trim($plain['email']));
            }
            $user->fill($plain);
            $user->forceFill(array_intersect_key($data, array_flip(['default_branch_id', 'discount_limit_percent', 'cash_shift_rule'])))->save();
            $this->audit->log('user_updated', $user->getMorphClass(), $user->id, null, ['fields' => array_keys($data)]);

            return $user;
        });
    }

    public function setActive(User $actor, User $user, bool $active): User
    {
        $this->assertMayManage($actor, $user);

        if (! $active && $actor->is($user)) {
            throw ValidationException::withMessages(['user' => 'You cannot deactivate your own account.']);
        }

        return DB::transaction(function () use ($user, $active) {
            if ($active) {
                $this->limits->assertCanAddUser((string) $user->company_id);
            } else {
                $this->assertNotLastOwner($user);
            }

            $user->forceFill(['is_active' => $active])->save();

            if (! $active) {
                $this->killAccess($user);
            }

            $this->audit->log($active ? 'user_activated' : 'user_deactivated', $user->getMorphClass(), $user->id);

            return $user;
        });
    }

    /** @return string the new temporary password (shown once; only its hash is stored) */
    public function resetPassword(User $actor, User $user): string
    {
        $this->assertMayManage($actor, $user);

        return DB::transaction(function () use ($user) {
            $temp = $this->temporaryPassword();
            $user->forceFill([
                'password' => $temp, 'must_change_password' => true, 'password_changed_at' => null,
                'temp_password_expires_at' => now()->addHours((int) config('access.password.temp_password_hours')),
            ])->save();
            $this->killAccess($user);
            $this->audit->log('password_reset', $user->getMorphClass(), $user->id);

            return $temp;
        });
    }

    /** @param  list<string>  $roleIds */
    public function syncRoles(User $actor, User $user, array $roleIds): User
    {
        $this->assertMayManage($actor, $user);
        $this->assertNotSelf($actor, $user, 'roles');
        $companyId = (string) $user->company_id;

        return DB::transaction(function () use ($actor, $user, $roleIds, $companyId) {
            $roles = $this->rolesFor($actor, $companyId, $roleIds);
            $currentlyOwner = $this->guard->isOwner($user);

            if ($currentlyOwner && ! $roles->contains('name', GrantGuard::OWNER_ROLE)) {
                $this->guard->assertMayTouchOwnerRole($actor);
                $this->assertNotLastOwner($user);
            }

            $this->inTeam($companyId, fn () => $user->syncRoles($roles));
            $this->effective->flush($user);

            return $user;
        });
    }

    /** @param  list<string>  $branchIds */
    public function syncBranches(User $actor, User $user, array $branchIds, ?string $defaultBranchId = null): User
    {
        $this->assertMayManage($actor, $user);
        $companyId = (string) $user->company_id;

        return DB::transaction(function () use ($user, $branchIds, $defaultBranchId, $companyId) {
            $ids = $this->branchesFor($companyId, $branchIds);
            $user->branches()->sync(collect($ids)->mapWithKeys(fn ($id) => [$id => ['company_id' => $companyId]])->all());
            $default = $defaultBranchId ?? ($user->default_branch_id !== null && in_array($user->default_branch_id, $ids, true) ? $user->default_branch_id : ($ids[0] ?? null));

            if ($default !== null && ! in_array($default, $ids, true)) {
                throw ValidationException::withMessages(['default_branch_id' => 'The default branch must be one of the user\'s branches.']);
            }

            $user->forceFill(['default_branch_id' => $default])->save();
            $this->audit->log('user_branches_set', $user->getMorphClass(), $user->id, null, ['branches' => $ids]);

            return $user;
        });
    }

    /**
     * Per-user overrides: extra DIRECT grants (Spatie direct permissions) and per-user DENIES (user_permission_denies).
     *
     * @param  list<string>  $grants  permission names
     * @param  list<array{permission: string, reason?: ?string}>  $denies
     * @return array{grants: list<string>, denies: list<array{permission: string, reason: ?string}>}
     */
    public function setOverrides(User $actor, User $user, array $grants, array $denies): array
    {
        $this->assertMayManage($actor, $user);
        $this->assertNotSelf($actor, $user, 'overrides');
        $companyId = (string) $user->company_id;
        $grants = array_values(array_unique($grants));
        $denyMap = collect($denies)->mapWithKeys(fn ($d) => [$d['permission'] => $d['reason'] ?? null])->all();

        $unknown = array_diff([...$grants, ...array_keys($denyMap)], PermissionCatalog::all());
        if ($unknown !== []) {
            throw ValidationException::withMessages(['permissions' => 'Unknown permission: '.implode(', ', $unknown)]);
        }

        $this->guard->assertCanGrant($actor, $grants, 'grants');

        DB::transaction(function () use ($actor, $user, $grants, $denyMap, $companyId) {
            // direct grants (audited by the Spatie attach/detach listener)
            $before = $this->inTeam($companyId, fn () => $user->permissions()->pluck('name')->all());
            $this->inTeam($companyId, fn () => $user->syncPermissions($grants));

            // denies: replace the set
            $ids = Permission::query()->whereIn('name', array_keys($denyMap))->pluck('id', 'name');
            DB::table('user_permission_denies')->where('user_id', $user->getKey())->where('company_id', $companyId)->whereNotIn('permission_id', $ids->values())->delete();

            foreach ($denyMap as $name => $reason) {
                DB::table('user_permission_denies')->upsert([[
                    'id' => Str::uuid7()->toString(), 'company_id' => $companyId, 'user_id' => $user->getKey(), 'permission_id' => $ids[$name],
                    'reason' => $reason === null ? null : mb_substr($reason, 0, 255), 'created_by' => $actor->company_id === $companyId ? $actor->getKey() : null,
                    'created_at' => now(), 'updated_at' => now(),
                ]], ['user_id', 'permission_id'], ['reason', 'updated_at']);
            }

            $this->audit->log('permission_overrides_set', $user->getMorphClass(), $user->id, ['grants' => $before], ['grants' => $grants, 'denies' => array_keys($denyMap)]);
        });

        $this->effective->flush($user);

        return ['grants' => $grants, 'denies' => collect($denyMap)->map(fn ($r, $p) => ['permission' => $p, 'reason' => $r])->values()->all()];
    }

    /** @return array{grants: list<string>, denies: list<array{permission: string, reason: ?string}>} */
    public function overrides(User $user): array
    {
        $companyId = (string) $user->company_id;

        return [
            'grants' => DB::table('model_has_permissions as mhp')->join('permissions as p', 'p.id', '=', 'mhp.permission_id')
                ->where('mhp.model_id', $user->getKey())->where('mhp.model_type', $user->getMorphClass())->where('mhp.company_id', $companyId)->orderBy('p.name')->pluck('p.name')->all(),
            'denies' => DB::table('user_permission_denies as d')->join('permissions as p', 'p.id', '=', 'd.permission_id')
                ->where('d.user_id', $user->getKey())->where('d.company_id', $companyId)->orderBy('p.name')->get(['p.name as permission', 'd.reason'])
                ->map(fn ($r) => ['permission' => $r->permission, 'reason' => $r->reason])->all(),
        ];
    }

    /** Pronounceable-enough one-time password; symbols excluded so it survives being read out at the counter. */
    public function temporaryPassword(): string
    {
        return Str::password(14, symbols: false);
    }

    /** @return Collection<int, Role> */
    private function rolesFor(User $actor, string $companyId, array $roleIds)
    {
        $roles = Role::query()->where('company_id', $companyId)->whereIn('id', $roleIds)->get();

        if ($roles->count() !== count(array_unique($roleIds))) {
            throw ValidationException::withMessages(['role_ids' => 'One or more roles do not exist in this company.']);
        }

        if ($roles->contains('name', 'Patient')) {
            throw ValidationException::withMessages(['role_ids' => 'The Patient role is only for portal logins.']);
        }

        if ($roles->contains('name', 'Referring Doctor')) {
            throw ValidationException::withMessages(['role_ids' => 'The Referring Doctor role is only for doctor-portal logins.']);
        }

        if ($roles->contains('name', GrantGuard::OWNER_ROLE)) {
            $this->guard->assertMayTouchOwnerRole($actor);
        }

        $permissions = DB::table('role_has_permissions as rhp')->join('permissions as p', 'p.id', '=', 'rhp.permission_id')
            ->whereIn('rhp.role_id', $roles->pluck('id'))->pluck('p.name')->unique()->values()->all();
        $this->guard->assertCanGrant($actor, $permissions, 'role_ids');

        return $roles;
    }

    /** @return list<string> */
    private function branchesFor(string $companyId, array $branchIds): array
    {
        $ids = array_values(array_unique($branchIds));
        $found = DB::table('branches')->where('company_id', $companyId)->whereNull('deleted_at')->whereIn('id', $ids)->pluck('id')->all();

        if (count($found) !== count($ids)) {
            throw ValidationException::withMessages(['branch_ids' => 'One or more branches do not exist in this company.']);
        }

        return $ids;
    }

    private function assertMayManage(User $actor, User $target): void
    {
        if ($target->company_id === null || $target->company_id !== ($this->tenant->companyId())) {
            abort(404);
        }

        if ($target->account_type !== 'staff') {
            abort(404);
        }

        if ($this->guard->isOwner($target) && ! $this->guard->actorIsOwner($actor)) {
            throw ValidationException::withMessages(['user' => 'Only an Owner can change an Owner account.']);
        }
    }

    private function assertNotSelf(User $actor, User $target, string $what): void
    {
        if ($actor->is($target) && $actor->company_id !== null) {
            throw ValidationException::withMessages(['user' => "You cannot change your own {$what}; ask another administrator."]);
        }
    }

    private function assertNotLastOwner(User $user): void
    {
        if (! $this->guard->isOwner($user)) {
            return;
        }

        $others = DB::table('model_has_roles as mhr')->join('roles as r', 'r.id', '=', 'mhr.role_id')->join('users as u', 'u.id', '=', 'mhr.model_id')
            ->where('r.company_id', $user->company_id)->where('r.name', GrantGuard::OWNER_ROLE)->where('mhr.model_type', $user->getMorphClass())
            ->where('u.is_active', true)->whereNull('u.deleted_at')->where('u.id', '!=', $user->getKey())->exists();

        if (! $others) {
            throw ValidationException::withMessages(['user' => 'The company must keep at least one active Owner.']);
        }
    }

    /** Sign the user out everywhere: API tokens and database sessions. */
    private function killAccess(User $user): void
    {
        $user->tokens()->delete();
        DB::table('sessions')->where('user_id', $user->getKey())->delete();
    }

    private function inTeam(string $companyId, \Closure $callback): mixed
    {
        $previous = $this->registrar->getPermissionsTeamId();
        $this->registrar->setPermissionsTeamId($companyId);

        try {
            return $callback();
        } finally {
            $this->registrar->setPermissionsTeamId($previous);
        }
    }
}
