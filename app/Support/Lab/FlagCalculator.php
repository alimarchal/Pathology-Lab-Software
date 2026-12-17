<?php

namespace App\Support\Lab;

/**
 * Result flags. Normal limits are INCLUSIVE (a value equal to `low` or `high` is normal); critical limits are INCLUSIVE too
 * (a value equal to a critical limit is critical: when in doubt the call is made). Critical wins over low/high.
 * A bound that is null does not exist (half-open range). With no usable range the flag is null (nothing is claimed).
 * Qualified values ("<0.5", ">200") only get a flag when the qualifier alone proves it.
 */
final class FlagCalculator
{
    /** @return array{numeric: ?float, qualifier: ?string} qualifier is one of < <= > >= when the entry was written like "<0.5" */
    public static function parse(?string $raw): array
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return ['numeric' => null, 'qualifier' => null];
        }
        if (preg_match('/^(<=|>=|<|>)\s*(\d+(?:\.\d+)?)$/', $raw, $m)) {
            return ['numeric' => (float) $m[2], 'qualifier' => $m[1]];
        }
        if (preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/', $raw)) {
            return ['numeric' => (float) $raw, 'qualifier' => null];
        }

        return ['numeric' => null, 'qualifier' => null];
    }

    /**
     * @param  array{low?: ?float, high?: ?float, critical_low?: ?float, critical_high?: ?float}  $range
     */
    public static function flag(?float $value, array $range, ?string $qualifier = null): ?string
    {
        if ($value === null) {
            return null;
        }
        $low = $range['low'] ?? null;
        $high = $range['high'] ?? null;
        $critLow = $range['critical_low'] ?? null;
        $critHigh = $range['critical_high'] ?? null;

        if ($low === null && $high === null && $critLow === null && $critHigh === null) {
            return null;
        }

        if ($qualifier !== null) {
            // "<x": the true value is below x; it is surely low only when x itself is at or under the limit.
            if ($qualifier === '<' || $qualifier === '<=') {
                return match (true) {
                    $critLow !== null && $value <= $critLow => 'critical_low',
                    $low !== null && $value <= $low => 'low',
                    default => null,
                };
            }

            return match (true) {
                $critHigh !== null && $value >= $critHigh => 'critical_high',
                $high !== null && $value >= $high => 'high',
                default => null,
            };
        }

        return match (true) {
            $critLow !== null && $value <= $critLow => 'critical_low',
            $critHigh !== null && $value >= $critHigh => 'critical_high',
            $low !== null && $value < $low => 'low',
            $high !== null && $value > $high => 'high',
            default => 'normal',
        };
    }

    /** Inside the normal range but within $percent of the range width from a limit (needs both limits). */
    public static function borderline(?float $value, array $range, ?float $percent = null): bool
    {
        $percent ??= (float) config('lab.borderline_percent', 5);
        $low = $range['low'] ?? null;
        $high = $range['high'] ?? null;

        if ($value === null || $low === null || $high === null || $percent <= 0 || $high <= $low) {
            return false;
        }
        if (self::flag($value, $range) !== 'normal') {
            return false;
        }
        $margin = ($high - $low) * $percent / 100;

        return $value - $low <= $margin || $high - $value <= $margin;
    }

    public static function isCritical(?string $flag): bool
    {
        return $flag === 'critical_low' || $flag === 'critical_high';
    }

    /** True when the flag is anything but normal/none (for auto-verify and "abnormal" styling). */
    public static function isAbnormal(?string $flag): bool
    {
        return $flag !== null && $flag !== 'normal';
    }
}
