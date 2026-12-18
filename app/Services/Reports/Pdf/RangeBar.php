<?php

namespace App\Services\Reports\Pdf;

/**
 * Horizontal range bar for the printed report: a grey track, the reference band shaded, and a marker where the value sits. Pure function (numbers in,
 * SVG data URI out; input is cast to float, nothing user-supplied reaches the markup), no text inside the SVG (mPDF font-free), A4 friendly (28 x 3.2 mm).
 *
 * The position carries the meaning, the colour only adds to it: green inside the range, amber outside, red for a critical flag. A value beyond the drawn
 * span sits at the edge of the bar. Returns null when there is nothing meaningful to draw (no numeric value, or no usable range).
 */
final class RangeBar
{
    public static function dataUri(?float $value, ?float $low, ?float $high, ?string $flag = null, float $widthMm = 28.0, float $heightMm = 3.2): ?string
    {
        if ($value === null || ($low === null && $high === null) || ($low !== null && $high !== null && $high <= $low) || ! is_finite($value)) {
            return null;
        }

        [$d0, $d1, $b0, $b1] = self::domain($value, $low, $high);
        $w = 300.0;
        $h = 32.0;
        $x = fn (float $v) => round(max(5.0, min($w - 5.0, ($v - $d0) / ($d1 - $d0) * $w)), 1);
        $colour = match (true) {
            str_starts_with((string) $flag, 'critical') => '#B91C1C',
            in_array($flag, [null, '', 'normal'], true) => '#15803D',
            default => '#B45309',
        };

        $bx0 = $x($b0);
        $bx1 = $x($b1);
        $vx = $x($value);

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$widthMm.'mm" height="'.$heightMm.'mm" viewBox="0 0 '.$w.' '.$h.'">'
            .'<rect x="0" y="13" width="'.$w.'" height="9" fill="#E5E7EB"/>'
            .'<rect x="'.$bx0.'" y="13" width="'.max(1.0, $bx1 - $bx0).'" height="9" fill="#BFE3C8"/>'
            .'<rect x="'.$bx0.'" y="10" width="2" height="15" fill="#4B5563"/><rect x="'.($bx1 - 2).'" y="10" width="2" height="15" fill="#4B5563"/>'
            .'<polygon points="'.($vx - 8).',1 '.($vx + 8).',1 '.$vx.',14" fill="'.$colour.'"/>'
            .'<rect x="'.($vx - 1.5).'" y="13" width="3" height="9" fill="'.$colour.'"/>'
            .'</svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** @return array{0: float, 1: float, 2: float, 3: float} drawn span start / end and the reference band start / end */
    private static function domain(float $value, ?float $low, ?float $high): array
    {
        if ($low !== null && $high !== null) {
            $span = $high - $low;

            return [$low - $span * 0.6, $high + $span * 0.6, $low, $high];
        }

        if ($high !== null) { // "< high": the band runs from zero (or from the lowest sensible start) up to the limit
            $start = $high > 0 ? 0.0 : $high * 2;

            return [$start, $start + ($high - $start) * 1.6, $start, $high];
        }

        $low ??= 0.0; // "> low"
        $end = $low > 0 ? $low * 2 : $low + 1;

        return [$low > 0 ? 0.0 : $low - 1, $end, $low, $end];
    }
}
