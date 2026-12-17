<?php

namespace App\Policies;

class ResultPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'results.view', 'view' => 'results.view', 'enter' => 'results.enter', 'verify' => 'results.verify', 'approve' => 'results.approve', 'amend' => 'results.amend', 'notifyCritical' => 'results.notify_critical'];
}
