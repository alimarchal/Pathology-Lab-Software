<?php

namespace App\Services\Reports\Pdf;

/**
 * Trend chart of one parameter for the printed report: the reference band shaded, a thin line through the patient's values, one dot per result coloured
 * by its flag (green normal, amber outside, red critical) and the newest dot larger with a white ring. Time on the x axis is proportional (a result from two
 * years ago is far from last week's). No text inside the SVG (axis labels are printed as normal HTML around it). Pure and deterministic; input cast to float.
 */
final class TrendChart
{
    /**
     * @param  list<array{value: float, flag?: ?string, at?: ?int}>  $points  oldest -> newest
     * @return string|null data URI, or null with fewer than two numeric points
     */
    public static function dataUri(array $points, ?float $low = null, ?float $high = null, float $widthMm = 90.0, float $heightMm = 27.0): ?string
    {
        $points = array_values(array_filter($points, fn ($p) => isset($p['value']) && is_finite((float) $p['value'])));

        if (count($points) < 2) {
            return null;
        }

        $w = $widthMm * 10;
        $h = $heightMm * 10;
        [$l, $r, $t, $b] = [10.0, 10.0, 14.0, 14.0];
        $values = array_map(fn ($p) => (float) $p['value'], $points);
        $min = min($values);
        $max = max($values);

        foreach ([$low, $high] as $bound) {
            if ($bound !== null) {
                $min = min($min, $bound);
                $max = max($max, $bound);
            }
        }

        $pad = ($max - $min) > 0 ? ($max - $min) * 0.12 : max(abs($max) * 0.1, 1.0);
        $min -= $pad;
        $max += $pad;
        $y = fn (float $v) => round($h - $b - ($h - $t - $b) * ($v - $min) / ($max - $min), 1);

        $times = array_map(fn ($p) => $p['at'] ?? null, $points);
        $timed = ! in_array(null, $times, true) && max($times) > min($times);
        $x = fn (int $i) => round($l + ($w - $l - $r) * ($timed ? ($times[$i] - min($times)) / (max($times) - min($times)) : $i / (count($points) - 1)), 1);

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$widthMm.'mm" height="'.$heightMm.'mm" viewBox="0 0 '.$w.' '.$h.'">'
            .'<rect x="0" y="0" width="'.$w.'" height="'.$h.'" fill="#FFFFFF" stroke="#D1D5DB" stroke-width="1"/>';

        if ($low !== null && $high !== null && $high > $low) {
            $svg .= '<rect x="'.$l.'" y="'.$y($high).'" width="'.($w - $l - $r).'" height="'.max(1.0, $y($low) - $y($high)).'" fill="#DDF0E2"/>';
        } elseif ($high !== null) {
            $svg .= '<rect x="'.$l.'" y="'.$y($high).'" width="'.($w - $l - $r).'" height="'.max(1.0, ($h - $b) - $y($high)).'" fill="#DDF0E2"/>';
        } elseif ($low !== null) {
            $svg .= '<rect x="'.$l.'" y="'.$t.'" width="'.($w - $l - $r).'" height="'.max(1.0, $y($low) - $t).'" fill="#DDF0E2"/>';
        }

        $svg .= '<line x1="'.$l.'" y1="'.($h - $b).'" x2="'.($w - $r).'" y2="'.($h - $b).'" stroke="#9CA3AF" stroke-width="1"/>';
        $line = [];

        foreach ($points as $i => $p) {
            $line[] = $x($i).','.$y((float) $p['value']);
        }

        $svg .= '<polyline points="'.implode(' ', $line).'" fill="none" stroke="#374151" stroke-width="2"/>';

        foreach ($points as $i => $p) {
            $last = $i === count($points) - 1;
            $fill = self::colour($p['flag'] ?? null);
            $svg .= '<circle cx="'.$x($i).'" cy="'.$y((float) $p['value']).'" r="'.($last ? 6 : 4.2).'" fill="'.$fill.'"'.($last ? ' stroke="#FFFFFF" stroke-width="2"' : '').'/>';
        }

        return 'data:image/svg+xml;base64,'.base64_encode($svg.'</svg>');
    }

    public static function colour(?string $flag): string
    {
        return match (true) {
            str_starts_with((string) $flag, 'critical') => '#B91C1C',
            in_array($flag, [null, '', 'normal'], true) => '#15803D',
            default => '#B45309',
        };
    }
}
