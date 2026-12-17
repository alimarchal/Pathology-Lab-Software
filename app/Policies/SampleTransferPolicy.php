<?php

namespace App\Policies;

use App\Models\User;

/** View = may send or receive (or see samples); send / receive map to their own permissions. Branch rules live in SampleTransferService. */
class SampleTransferPolicy extends PermissionPolicy
{
    protected array $map = ['create' => 'samples.transfer', 'send' => 'samples.transfer', 'receive' => 'samples.receive_transfer'];

    public function viewAny(User $user): bool
    {
        return $user->can('samples.transfer') || $user->can('samples.receive_transfer');
    }

    public function view(User $user): bool
    {
        return $this->viewAny($user);
    }
}
