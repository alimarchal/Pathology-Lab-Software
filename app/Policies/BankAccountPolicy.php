<?php

namespace App\Policies;

class BankAccountPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'accounting.view', 'view' => 'accounting.view', 'create' => 'accounting.banks_manage', 'update' => 'accounting.banks_manage', 'reconcile' => 'accounting.banks_manage'];
}
