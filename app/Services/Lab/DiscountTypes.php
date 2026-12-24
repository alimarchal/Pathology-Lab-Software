<?php

namespace App\Services\Lab;

use App\Exceptions\LabRuleViolation;
use App\Support\Lab\LabSettings;

/**
 * The lab's own kinds of discount (staff, needy, free of charge ...), kept in the setting `billing.discount_types`. Each has a usual size and a
 * ceiling that nobody passes with that type; who may give it without approval is a separate question (DiscountAuthority).
 *
 * @phpstan-type DiscountType array{key: string, name: string, name_ur: string, mode: string, value: float, max_percent: float, active: bool}
 */
final class DiscountTypes
{
    public const KEY = 'billing.discount_types';

    /** @return list<DiscountType> */
    public function all(): array
    {
        return array_map(fn (array $t) => [
            'key' => (string) $t['key'], 'name' => (string) $t['name'], 'name_ur' => (string) ($t['name_ur'] ?? ''), 'mode' => $t['mode'] === 'amount' ? 'amount' : 'percent',
            'value' => (float) $t['value'], 'max_percent' => (float) $t['max_percent'], 'active' => (bool) $t['active'],
        ], array_values((array) LabSettings::get(self::KEY, [])));
    }

    /** @return list<DiscountType> */
    public function active(): array
    {
        return array_values(array_filter($this->all(), fn (array $t) => $t['active']));
    }

    /**
     * The type somebody picked, or null when none was. A type the lab removed or switched off is refused.
     *
     * @return DiscountType|null
     */
    public function pick(?string $key): ?array
    {
        if ($key === null || $key === '') {
            return null;
        }

        foreach ($this->active() as $type) {
            if ($type['key'] === $key) {
                return $type;
            }
        }

        throw new LabRuleViolation('This type of discount is no longer offered.', 'discount_type_unknown', 422);
    }

    /** @param  DiscountType|null  $type */
    public function assertWithin(?array $type, float $percent): void
    {
        if ($type !== null && $percent > $type['max_percent']) {
            throw new LabRuleViolation("\"{$type['name']}\" allows at most ".rtrim(rtrim(number_format($type['max_percent'], 2, '.', ''), '0'), '.').'%.', 'discount_type_limit', 422, ['max_percent' => $type['max_percent']]);
        }
    }
}
