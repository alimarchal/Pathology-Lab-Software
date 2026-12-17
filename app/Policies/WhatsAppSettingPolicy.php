<?php

namespace App\Policies;

/** Settings > Integrations: viewing needs settings.view, changing options / running checks / test sends needs settings.update. */
class WhatsAppSettingPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'settings.view', 'view' => 'settings.view', 'update' => 'settings.update', 'check' => 'settings.update', 'test' => 'settings.update'];
}
