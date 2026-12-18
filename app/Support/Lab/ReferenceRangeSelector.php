<?php

namespace App\Support\Lab;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Picks the reference range that applies to ONE patient on ONE date for one parameter.
 * Age is in days (so neonates/children resolve exactly), bands are [age_min_days, age_max_days) and effective dates are [from, to).
 * A sex-specific row beats an `any` row; among equals the newest effective_from wins, then the narrowest age band.
 */
final class ReferenceRangeSelector
{
    /** shown instead of a range when a patient under 18 y falls outside every stored band: the adult range is never used as a stand-in */
    public const NO_PAEDIATRIC_TEXT = 'No validated paediatric reference range: refer to age-specific source';

    /** 18 years in days (the age unit of reference_ranges) */
    public const ADULT_FROM_DAYS = 6570;

    public static function ageDays(CarbonInterface|string $dob, CarbonInterface|string|null $on = null): int
    {
        $dob = Carbon::parse($dob)->startOfDay();
        $on = Carbon::parse($on ?? now())->startOfDay();

        return max(0, (int) floor($dob->diffInDays($on, false)));
    }

    /**
     * @param  iterable<object|array>  $ranges  rows of reference_ranges for ONE parameter
     * @param  bool  $pregnant  a `pregnancy` context range applies (and beats a general one) only for a pregnant patient; for everybody else it is ignored.
     *                          No pregnancy values are shipped (docs/clinical/pregnancy-ranges.md): without one, the general range is used as before.
     */
    public static function select(iterable $ranges, string $sex, int $ageDays, CarbonInterface|string|null $on = null, bool $pregnant = false): object|array|null
    {
        $day = Carbon::parse($on ?? now())->toDateString();
        $best = null;
        $bestKey = null;

        foreach ($ranges as $r) {
            $get = fn (string $k) => is_array($r) ? ($r[$k] ?? null) : ($r->{$k} ?? null);

            if ($get('deleted_at') !== null) {
                continue;
            }
            $rowSex = $get('sex');
            if ($rowSex !== 'any' && $rowSex !== $sex) {
                continue;
            }
            $pregnancyRow = $get('context') === 'pregnancy';
            if ($pregnancyRow && ! $pregnant) {
                continue;
            }
            $min = (int) $get('age_min_days');
            $max = $get('age_max_days');
            if ($ageDays < $min || ($max !== null && $ageDays >= (int) $max)) {
                continue;
            }
            $from = self::date($get('effective_from'));
            $to = self::date($get('effective_to'));
            if (($from !== null && $day < $from) || ($to !== null && $day >= $to)) {
                continue;
            }

            $key = [$pregnancyRow ? 1 : 0, $rowSex === 'any' ? 0 : 1, $from ?? '0000-00-00', -(($max === null ? 2147483647 : (int) $max) - $min)];
            if ($bestKey === null || $key > $bestKey) {
                $best = $r;
                $bestKey = $key;
            }
        }

        return $best;
    }

    /**
     * Stand-in for "no range" when a patient under 18 y matches no stored band of a parameter that does have ranges for other ages.
     * Carries only text: no bounds (so nothing is flagged), no id (so no range is recorded against the result).
     *
     * @param  iterable<object|array>  $ranges  rows of reference_ranges for ONE parameter
     */
    public static function paediatricGap(iterable $ranges, int $ageDays): ?object
    {
        if ($ageDays >= self::ADULT_FROM_DAYS) {
            return null;
        }
        foreach ($ranges as $r) {
            if ((is_array($r) ? ($r['deleted_at'] ?? null) : ($r->deleted_at ?? null)) === null) {
                return (object) ['id' => null, 'low' => null, 'high' => null, 'critical_low' => null, 'critical_high' => null, 'text_range' => self::NO_PAEDIATRIC_TEXT];
            }
        }

        return null;
    }

    /** Printable range: "low - high", "< high", "> low" or the free-text range. */
    public static function display(object|array|null $range): ?string
    {
        if ($range === null) {
            return null;
        }
        $get = fn (string $k) => is_array($range) ? ($range[$k] ?? null) : ($range->{$k} ?? null);
        $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 6, '.', ''), '0'), '.');
        $low = $get('low');
        $high = $get('high');

        return match (true) {
            $low !== null && $high !== null => $fmt($low).' - '.$fmt($high),
            $high !== null => '< '.$fmt($high),
            $low !== null => '> '.$fmt($low),
            default => $get('text_range'),
        };
    }

    private static function date(mixed $v): ?string
    {
        return $v === null ? null : Carbon::parse($v)->toDateString();
    }
}
