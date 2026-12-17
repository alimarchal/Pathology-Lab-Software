<?php

namespace App\Policies;

class ReferrerCommissionPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'commissions.view', 'view' => 'commissions.view', 'manage' => 'commissions.manage', 'pay' => 'commissions.pay'];
}
