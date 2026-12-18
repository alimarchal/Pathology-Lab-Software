<?php

namespace App\Policies;

use App\Models\User;

/**
 * Entry point only: holding results.X or imaging.X lets the request reach the service. WHICH lines the user may act on is decided per
 * department in the services (WorkflowResolver: imaging departments need imaging.*, all others results.*), and the rest is reported as skipped/forbidden.
 */
class NarrativeResultPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'results.view', 'view' => 'results.view', 'notifyCritical' => 'results.notify_critical'];

    /** @var array<string, string> */
    private const SCOPED = ['enter' => 'enter', 'verify' => 'verify', 'approve' => 'approve', 'amend' => 'amend'];

    public function __call(string $ability, array $arguments): bool
    {
        $user = $arguments[0] ?? null;
        if (isset(self::SCOPED[$ability]) && $user instanceof User) {
            return $user->can('results.'.self::SCOPED[$ability]) || $user->can('imaging.'.self::SCOPED[$ability]);
        }

        return parent::__call($ability, $arguments);
    }
}
