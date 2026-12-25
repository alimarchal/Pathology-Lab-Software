<?php

namespace App\Policies;

use App\Models\User;
use App\Services\Accounting\ReportScope;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Auth\Access\Response;

/** A period belongs to the whole company: closing, opening or locking it needs the permission AND work in every branch. Others ask (`request`). */
class AccountingPeriodPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'accounting.view', 'view' => 'accounting.view'];

    public function manage(User $user): Response
    {
        if (! $user->can('accounting.periods_manage')) {
            return Response::deny();
        }

        return ReportScope::worksInEveryBranch(app(CurrentTenant::class), $user) ? Response::allow()
            : Response::deny('A month is closed, opened or locked for every branch at once. Only someone who works in all branches can do it; ask them from Books > Periods.');
    }

    /** Ask for a closed month: people who write entries but may not open it themselves. */
    public function request(User $user): bool
    {
        return ($user->can('accounting.journal_create') || $user->can('accounting.periods_manage')) && $this->manage($user)->denied();
    }

    public function close(User $user): Response
    {
        return $this->manage($user);
    }

    public function reopen(User $user): Response
    {
        return $this->manage($user);
    }

    public function lock(User $user): Response
    {
        return $this->manage($user);
    }
}
