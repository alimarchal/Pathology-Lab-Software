<?php

namespace App\Policies;

class SamplePolicy extends PermissionPolicy
{
    protected array $map = ['viewAny' => 'samples.view', 'view' => 'samples.view', 'collect' => 'samples.collect', 'receive' => 'samples.receive', 'reject' => 'samples.reject', 'editBarcode' => 'samples.edit_barcode'];
}
