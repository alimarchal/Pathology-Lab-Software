<?php

namespace App\Services\Reports\Pdf;

/**
 * Tiny trend line for the printed report. Black / grey only (survives a b/w photocopy and a greyscale laser printer): a thin black line,
 * grey dots for earlier values, a solid black dot for today's value, a pale band for the reference range. Pure function: numbers in,
 * SVG data URI out; it never reads anything and the input is cast to float, so nothing user-supplied reaches the markup.
 */
final class Sparkline
{
    /**
     * @param  list<?float>  $values  oldest -> newest, the LAST one is the value on this report; null entries are skipped
     * @return string|null data URI, or null when fewer than two numeric points exist
     */
    public static function dataUri(array $values, ?float $low = null, ?float $high = null, float $widthMm = 17.0, float $heightMm = 5.0): ?string
    {
        $pts = array_values(array_filter($values, fn ($v) => $v !== null));

        if (count($pts) < 2) {
            return null;
        }

        // 10 user units per mm
        $w = $widthMm * 10;
        $h = $heightMm * 10;
        $pad = 6.0;
        $min = min($pts);
        $max = max($pts);

        foreach ([$low, $high] as $b) {
            if ($b !== null) {
                $min = min($min, $b);
                $max = max($max, $b);
            }
        }

        $span = $max - $min;
        $span = $span > 0 ? $span : 1.0;
        $x = fn (int $i) => round($pad + ($w - 2 * $pad) * $i / (count($pts) - 1), 1);
        $y = fn (float $v) => round($h - $pad - ($h - 2 * $pad) * ($v - $min) / $span, 1);

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$widthMm.'mm" height="'.$heightMm.'mm" viewBox="0 0 '.$w.' '.$h.'">';

        if ($low !== null && $high !== null && $high > $low) {
            $y1 = $y($high);
            $svg .= '<rect x="0" y="'.$y1.'" width="'.$w.'" height="'.max(1.0, round($y($low) - $y1, 1)).'" fill="#E6E6E6"/>';
        }

        $line = [];
        foreach ($pts as $i => $v) {
            $line[] = $x($i).','.$y((float) $v);
        }

        $svg .= '<polyline points="'.implode(' ', $line).'" fill="none" stroke="#222222" stroke-width="2"/>';

        foreach ($pts as $i => $v) {
            $last = $i === count($pts) - 1;
            $svg .= '<circle cx="'.$x($i).'" cy="'.$y((float) $v).'" r="'.($last ? 4.6 : 3).'" fill="'.($last ? '#000000' : '#777777').'"/>';
        }

        return 'data:image/svg+xml;base64,'.base64_encode($svg.'</svg>');
    }
}
