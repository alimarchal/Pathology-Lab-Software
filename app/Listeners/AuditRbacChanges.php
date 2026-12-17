<?php

namespace App\Listeners;

use App\Models\Rbac\Permission;
use App\Models\Rbac\Role;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Spatie\Permission\Events\PermissionAttachedEvent;
use Spatie\Permission\Events\PermissionDetachedEvent;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;

/** Audits who got which role/permission (Spatie package events; enabled in config/permission.php). */
class AuditRbacChanges
{
    public function __construct(private AuditLogger $audit) {}

    public function roleAttached(RoleAttachedEvent $e): void
    {
        $this->log($e->model, 'role_assigned', 'roles', $this->names(Role::class, $e->rolesOrIds));
    }

    public function roleDetached(RoleDetachedEvent $e): void
    {
        $this->log($e->model, 'role_revoked', 'roles', $this->names(Role::class, $e->rolesOrIds));
    }

    public function permissionAttached(PermissionAttachedEvent $e): void
    {
        $this->log($e->model, 'permission_assigned', 'permissions', $this->names(Permission::class, $e->permissionsOrIds));
    }

    public function permissionDetached(PermissionDetachedEvent $e): void
    {
        $this->log($e->model, 'permission_revoked', 'permissions', $this->names(Permission::class, $e->permissionsOrIds));
    }

    /** @param  list<string>  $names */
    private function log(Model $subject, string $event, string $key, array $names): void
    {
        // users carry company_id; roles carry it as their team
        $companyId = $subject->getAttribute('company_id');

        if ($companyId === null || $names === []) {
            return;
        }

        $this->audit->custom((string) $companyId, null, $event, $subject->getMorphClass(), (string) $subject->getKey(), null, [$key => $names]);
    }

    /**
     * @param  class-string<Model>  $class
     * @return list<string>
     */
    private function names(string $class, mixed $items): array
    {
        $items = $items instanceof Model ? [$items] : (is_iterable($items) ? collect($items)->all() : [$items]);
        $ids = collect($items)->map(fn ($i) => $i instanceof Model ? $i->getKey() : $i)->filter(fn ($i) => is_string($i) && Str::isUuid($i))->all();
        $named = collect($items)->filter(fn ($i) => $i instanceof Model)->map->name->values()->all();

        return $named !== [] ? $named : $class::query()->whereIn('id', $ids)->pluck('name')->all();
    }
}
