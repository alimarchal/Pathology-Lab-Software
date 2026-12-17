<?php

namespace App\Policies;

class PatientPolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'patients.view', 'view' => 'patients.view', 'create' => 'patients.create', 'update' => 'patients.update', 'merge' => 'patients.merge'];
}
