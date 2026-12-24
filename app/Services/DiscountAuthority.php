<?php

namespace App\Services;

use App\Models\Billing\DiscountPolicy;
use App\Models\User;

/**
 * Who may give how much discount without approval. Limits come from discount_policies (role or permission scoped, branch rows
 * override company rows); the user's best matching limit wins. No matching policy = no self-service discount at all.
 * A limit written on the user themself (users.discount_limit_percent) replaces all of that, for approvers too.
 */
class DiscountAuthority
{
    /** @return array{percent: float, amount: ?float, requires_reason: bool, approval_permission: string} */
    public function limitFor(User $user): array
    {
        if ($user->discount_limit_percent !== null) {
            return ['percent' => (float) $user->discount_limit_percent, 'amount' => null, 'requires_reason' => true, 'approval_permission' => 'discounts.approve'];
        }

        $policies = DiscountPolicy::query()->where('is_active', true)->get();

        // a branch-specific row replaces the company-wide row of the same scope
        $effective = $policies->sortBy(fn ($p) => $p->branch_id === null ? 1 : 0)
            ->unique(fn ($p) => $p->scope_type.'|'.mb_strtolower($p->scope_name));

        $roles = $user->getRoleNames()->map(fn ($r) => mb_strtolower($r))->all();

        $applicable = $effective->filter(fn ($p) => $p->scope_type === 'role'
            ? in_array(mb_strtolower($p->scope_name), $roles, true)
            : $user->can($p->scope_name));

        if ($applicable->isEmpty()) {
            return ['percent' => 0.0, 'amount' => 0.0, 'requires_reason' => true, 'approval_permission' => 'discounts.approve'];
        }

        $best = $applicable->sortByDesc(fn ($p) => (float) $p->max_percent)->first();

        return [
            'percent' => (float) $best->max_percent,
            'amount' => $best->max_amount === null ? null : (float) $best->max_amount,
            'requires_reason' => (bool) $applicable->contains(fn ($p) => $p->requires_reason),
            'approval_permission' => $best->approval_permission,
        ];
    }

    /** Whoever approves discounts gives any size, unless a limit was written on them personally. */
    public function unlimited(User $user): bool
    {
        return $user->discount_limit_percent === null && $user->can('discounts.approve');
    }

    /** True when the requested discount is above the user's own authority and someone with the approval permission must sign it off. */
    public function needsApproval(User $user, float $percent, ?float $amount = null): bool
    {
        if ($this->unlimited($user)) {
            return false;
        }

        $limit = $this->limitFor($user);

        if ($percent > $limit['percent']) {
            return true;
        }

        return $amount !== null && $limit['amount'] !== null && $amount > $limit['amount'];
    }
}
