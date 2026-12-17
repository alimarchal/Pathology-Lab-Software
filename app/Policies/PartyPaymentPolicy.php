<?php

namespace App\Policies;

class PartyPaymentPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'accounting.view', 'view' => 'accounting.view', 'create' => 'accounting.payments_create', 'void' => 'accounting.payments_create'];
}
