<?php

namespace App\Policies;

use App\Models\User;

/**
 * Base for the lab policies: each ability is just "does the user hold the existing permission". Tenant isolation is already enforced
 * by the global scopes (a foreign id is a 404 before a policy runs), so policies do not repeat it.
 */
abstract class PermissionPolicy
{
    /** @var array<string, string> ability => permission name */
    protected array $map = [];

    public function __call(string $ability, array $arguments): bool
    {
        $permission = $this->map[$ability] ?? null;

        return $permission !== null && ($arguments[0] ?? null) instanceof User && $arguments[0]->can($permission);
    }
}
