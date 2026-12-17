<?php

namespace App\Policies;

/** The WhatsApp message log is visible to whoever sees Settings; sending and retrying needs the same right as delivering a report. */
class WhatsAppMessagePolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'settings.view', 'view' => 'settings.view', 'send' => 'reports.deliver', 'retry' => 'reports.deliver'];
}
