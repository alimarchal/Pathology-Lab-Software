<?php

namespace App\Services\Access;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * No privilege escalation: an administrator can only hand out permissions they hold themselves. The company Owner role is the
 * exception (it holds everything) and only an Owner may assign or remove the Owner role.
 */
class GrantGuard
{
    public const OWNER_ROLE = 'Owner';

    public function __construct(private readonly EffectivePermissions $effective) {}

    /** @param  list<string>  $permissions */
    public function assertCanGrant(User $actor, array $permissions, string $field = 'permissions'): void
    {
        if ($actor->company_id === null) {
            return; // platform admin acting inside a company
        }

        // a permission of a module the company does not use (for example Insurance while it is switched off) does nothing yet, so it never blocks a grant
        $permissions = array_values(array_filter($permissions, fn (string $p) => ! $this->effective->moduleOff($actor, $p)));
        $missing = array_values(array_diff($permissions, $this->effective->names($actor, delegated: false)));

        if ($missing !== []) {
            throw ValidationException::withMessages([$field => 'You cannot grant permissions you do not have yourself: '.implode(', ', array_slice($missing, 0, 5)).(count($missing) > 5 ? '…' : '')]);
        }
    }

    public function actorIsOwner(User $actor): bool
    {
        return $actor->company_id === null || $this->isOwner($actor);
    }

    /** Team-independent check (reads the pivot directly) so it works in jobs, tests and requests alike. */
    public function isOwner(User $user): bool
    {
        return DB::table('model_has_roles as mhr')->join('roles as r', 'r.id', '=', 'mhr.role_id')
            ->where('mhr.model_id', $user->getKey())->where('mhr.model_type', $user->getMorphClass())
            ->where('r.company_id', $user->company_id)->where('r.name', self::OWNER_ROLE)->exists();
    }

    public function assertMayTouchOwnerRole(User $actor): void
    {
        if (! $this->actorIsOwner($actor)) {
            throw ValidationException::withMessages(['roles' => 'Only an Owner can assign or remove the Owner role.']);
        }
    }
}
