<?php

namespace App\Policies;

class NarrativeResultPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'results.view', 'view' => 'results.view', 'enter' => 'results.enter', 'verify' => 'results.verify', 'approve' => 'results.approve', 'amend' => 'results.amend', 'notifyCritical' => 'results.notify_critical'];
}
