<?php

namespace App\Policies;

class OrderPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'orders.view', 'view' => 'orders.view', 'create' => 'orders.create', 'update' => 'orders.update', 'cancel' => 'orders.cancel', 'print' => 'orders.print'];
}
