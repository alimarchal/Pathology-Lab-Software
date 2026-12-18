<?php

namespace App\Policies;

/** Instruments and the machine library follow the existing Spatie permissions (teams = company); the tenant scope already hides other companies' rows. */
class InstrumentPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'instruments.view', 'view' => 'instruments.view', 'create' => 'instruments.manage', 'update' => 'instruments.manage'];
}
