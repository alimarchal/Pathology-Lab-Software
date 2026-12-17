<?php

namespace App\Policies;

class CashierShiftPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'shifts.open', 'open' => 'shifts.open', 'close' => 'shifts.close', 'viewAll' => 'shifts.view_all'];
}
