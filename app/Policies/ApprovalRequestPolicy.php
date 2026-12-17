<?php

namespace App\Policies;

use App\Models\Billing\ApprovalRequest;
use App\Models\User;
use App\Services\Lab\ApprovalRequestService;

class ApprovalRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canAny(['discounts.apply', 'discounts.approve', 'waivers.request', 'waivers.approve', 'payments.refund', 'payments.create']);
    }

    public function view(User $user, ApprovalRequest $request): bool
    {
        return $request->requested_by === $user->getKey() || $user->can(ApprovalRequestService::PERMISSION[$request->kind]);
    }

    /** Deciding needs the kind's approve permission; the DB (and the service) also forbid deciding your own request. */
    public function decide(User $user, ApprovalRequest $request): bool
    {
        return $request->requested_by !== $user->getKey() && $user->can(ApprovalRequestService::PERMISSION[$request->kind]);
    }

    public function cancel(User $user, ApprovalRequest $request): bool
    {
        return $request->requested_by === $user->getKey();
    }
}
