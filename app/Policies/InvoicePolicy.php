<?php

namespace App\Policies;

class InvoicePolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'invoices.view', 'view' => 'invoices.view', 'print' => 'invoices.print', 'pay' => 'payments.create'];
}
