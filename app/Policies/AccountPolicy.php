<?php

namespace App\Policies;

class AccountPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'accounting.view', 'view' => 'accounting.view', 'create' => 'accounting.chart_manage', 'update' => 'accounting.chart_manage', 'mapRoles' => 'accounting.chart_manage'];
}
