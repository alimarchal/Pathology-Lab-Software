<?php

namespace App\Policies;

class AccountingPeriodPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'accounting.view', 'view' => 'accounting.view', 'close' => 'accounting.periods_manage', 'reopen' => 'accounting.periods_manage', 'lock' => 'accounting.periods_manage'];
}
