<?php

namespace App\Services\Lab;

use App\Exceptions\LabRuleViolation;
use App\Models\User;
use App\Services\DiscountAuthority;
use App\Support\Lab\Money;

/** Checks a discount somebody wants to give and says how much it is and whether it may be applied at once or needs approval. Writes nothing. */
class DiscountPlanner
{
    public function __construct(private readonly DiscountAuthority $authority, private readonly DiscountTypes $types) {}

    /**
     * Limits are measured against the amount BEFORE any manual discount, together with what was already given, so several small discounts on one
     * invoice cannot add up past a limit.
     *
     * @param  array{mode?: string, value?: mixed, reason?: ?string, type?: ?string}|null  $discount
     * @param  int  $remainingCents  what can still be discounted
     * @param  int  $alreadyCents  manual discounts already on the invoice
     * @return array{amount_cents: int, mode: string, value: float, reason: string, apply: bool, type: array{type_key?: string, type_name?: string}}
     */
    public function plan(?array $discount, int $remainingCents, User $by, int $alreadyCents = 0): array
    {
        if ($discount === null || (float) ($discount['value'] ?? 0) <= 0) {
            return ['amount_cents' => 0, 'mode' => 'amount', 'value' => 0.0, 'reason' => '', 'apply' => false, 'type' => []];
        }
        if (! $by->can('discounts.apply')) {
            throw new LabRuleViolation('You are not allowed to give discounts.', 'discount_forbidden', 403);
        }

        $type = $this->types->pick($discount['type'] ?? null);
        $mode = (string) $discount['mode'];
        $value = (float) $discount['value'];
        $amount = $mode === 'percent' ? (int) round($remainingCents * $value / 100) : Money::cents($value);
        if ($amount <= 0 || $amount > $remainingCents) {
            throw new LabRuleViolation('The discount is larger than the order total.', 'discount_exceeds', 422, ['available' => Money::fmt($remainingCents)]);
        }

        $percent = round(($amount + $alreadyCents) / ($remainingCents + $alreadyCents) * 100, 2);
        $this->types->assertWithin($type, $percent);
        $reason = trim((string) ($discount['reason'] ?? ''));

        return [
            'amount_cents' => $amount, 'mode' => $mode, 'value' => $value, 'reason' => $reason !== '' ? $reason : (string) ($type['name'] ?? ''),
            'apply' => ! $this->authority->needsApproval($by, $percent, ($amount + $alreadyCents) / 100),
            'type' => $type === null ? [] : ['type_key' => $type['key'], 'type_name' => $type['name']],
        ];
    }
}
