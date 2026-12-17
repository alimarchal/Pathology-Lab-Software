<?php

namespace App\Policies;

class CommissionPayoutPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'commissions.view', 'view' => 'commissions.view', 'pay' => 'commissions.pay'];
}
