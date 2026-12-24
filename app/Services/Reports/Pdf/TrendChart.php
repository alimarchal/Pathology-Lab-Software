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

    /**
     * The large chart under a test with few results: a date axis, every value written at its point, today's point bigger and bold, the reference limits as
     * dashed lines with the range between them hatched (a few hair lines: cheap to print, readable without colour), and the words High / Normal / Low at the
     * side. `bands` replaces those zones when the lab's own reference text names more of them. Latin text and numbers are SVG text; other words come drawn.
     *
     * @param  array{low: ?float, high: ?float, points: list<array{value: float, text: string, flag: ?string, at: int, date: string}>}  $chart
     * @param  array{line?: string, mono?: bool, bands?: list<array{label: string, from: ?float, to: ?float}>, words?: array{high: string, normal: string, low: string}, urdu?: callable(string): ?array{0: string, 1: float, 2: float}}  $o  urdu: word -> [path in 1/10 mm, width, height]
     */
    public static function large(array $chart, float $widthMm, float $heightMm, array $o = []): ?string
    {
        $points = array_values($chart['points']);
        $n = count($points);

        if ($n < 2) {
            return null;
        }

        [$low, $high, $bands] = [$chart['low'], $chart['high'], $o['bands'] ?? []];
        [$w, $h] = [$widthMm * 10, $heightMm * 10];
        [$l, $r, $t, $b] = [95.0, $bands !== [] ? 230.0 : 140.0, 48.0, 52.0];
        $mono = $o['mono'] ?? false;
        $line = $mono ? '#000000' : ($o['line'] ?? '#1F3A5F');
        $limits = array_values(array_unique($bands !== [] ? array_filter(array_merge(array_column($bands, 'from'), array_column($bands, 'to')), fn ($v) => $v !== null) : array_filter([$low, $high], fn ($v) => $v !== null)));
        $all = [...array_map(fn ($p) => (float) $p['value'], $points), ...$limits];
        [$min, $max] = [min($all), max($all)];
        $pad = $max > $min ? ($max - $min) * 0.14 : max(abs($max) * 0.1, 1.0);
        [$min, $max] = [$min >= 0 ? max(0.0, $min - $pad) : $min - $pad, $max + $pad];
        $y = fn (float $v) => round($h - $b - ($h - $t - $b) * ($v - $min) / ($max - $min), 1);

        // "5.7 - 6.4" and ">= 6.5" meet at one line: where two limits would print on top of each other the upper one stays
        rsort($limits);
        $limits = array_reduce($limits, fn (array $kept, float $v) => $kept !== [] && $y($v) - $y(end($kept)) < 24 ? $kept : [...$kept, $v], []);

        // time runs to scale, but two visits close together still get room for their dates
        $first = $l + 90;
        $span = $w - $r - 90 - $first;
        $gaps = [];
        for ($i = 1; $i < $n; $i++) {
            $gaps[] = max(1, $points[$i]['at'] - $points[$i - 1]['at']);
        }
        $least = array_sum($gaps) * min(1.0 / ($n - 1), 185.0 / max(1.0, $span));
        $gaps = array_map(fn ($g) => max($g, $least), $gaps);
        $xs = [$first];
        foreach ($gaps as $g) {
            $xs[] = round(end($xs) + $span * $g / array_sum($gaps), 1);
        }

        $text = fn (float $x, float $yy, string $s, float $pt, string $fill = '#222222', string $anchor = 'middle', bool $bold = false) => '<text x="'.round($x - self::width($s) * $pt * 3.528 * (['middle' => 0.5, 'end' => 1.0][$anchor] ?? 0.0), 1).'" y="'.round($yy, 1).'" font-family="notosans" font-size="'.round($pt * 3.528, 1).'" text-anchor="start" fill="'.($mono ? '#000000' : $fill).'"'.($bold ? ' font-weight="bold"' : '').'>'.htmlspecialchars($s, ENT_QUOTES | ENT_XML1).'</text>';
        $rule = fn (float $x1, float $y1, float $x2, float $y2, string $stroke, float $width, string $dash = '') => '<line x1="'.round($x1, 1).'" y1="'.round($y1, 1).'" x2="'.round($x2, 1).'" y2="'.round($y2, 1).'" stroke="'.$stroke.'" stroke-width="'.$width.'"'.($dash !== '' ? ' stroke-dasharray="'.$dash.'"' : '').'/>';
        $grey = $mono ? '#555555' : '#8A8F98';
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$widthMm.'mm" height="'.$heightMm.'mm" viewBox="0 0 '.$w.' '.$h.'">';

        // the reference range: hair lines at 45 degrees between the limits (to the edge of the plot when there is only one)
        if ($low !== null || $high !== null) {
            [$top, $bottom] = [$high !== null ? $y($high) : $t, $low !== null ? $y($low) : $h - $b];
            $rise = $bottom - $top;
            for ($x = $l - $rise; $x < $w - $r; $x += 26) {
                [$x1, $x2] = [max($l, $x), min($w - $r, $x + $rise)];
                if ($x2 > $x1) {
                    $svg .= $rule($x1, $bottom - ($x1 - $x), $x2, $bottom - ($x2 - $x), $mono ? '#BBBBBB' : '#CFDCD2', 1.0);
                }
            }
        }

        foreach ($limits as $v) {
            $svg .= $rule($l, $y($v), $w - $r, $y($v), $grey, 1.6, '12,8').$text($l - 10, $y($v) + 8, self::number($v), 6.8, '#333333', 'end');
        }

        $svg .= $rule($l, $h - $b, $w - $r, $h - $b, $grey, 1.6);

        // the zones at the side
        $words = ($o['words'] ?? []) + ['high' => 'High', 'normal' => 'Normal', 'low' => 'Low'];
        $zones = $bands !== [] ? $bands : array_values(array_filter([
            $high !== null ? ['label' => $words['high'], 'from' => $high, 'to' => null] : null,
            $low !== null || $high !== null ? ['label' => $words['normal'], 'from' => $low, 'to' => $high] : null,
            $low !== null ? ['label' => $words['low'], 'from' => null, 'to' => $low] : null,
        ]));

        foreach ($zones as $z) {
            [$top, $bottom] = [$z['to'] !== null ? $y((float) $z['to']) : $t - 30, $z['from'] !== null ? $y((float) $z['from']) : $h - $b];
            if ($bottom - $top < 24) {
                continue; // no room for the word: the line and its number still show the limit
            }
            $mid = ($top + $bottom) / 2;
            $drawn = isset($o['urdu']) ? ($o['urdu'])($z['label']) : null;
            $svg .= $drawn !== null
                ? '<g transform="translate('.round($w - $r + 14, 1).','.round($mid - $drawn[2] / 2, 1).')"><path fill="'.($mono ? '#000000' : '#333333').'" d="'.$drawn[0].'"/></g>'
                : $text($w - $r + 14, $mid + 9, $z['label'], 7.0, '#333333', 'start');
        }

        $path = [];
        foreach ($points as $i => $p) {
            $path[] = $xs[$i].','.$y((float) $p['value']);
        }
        $svg .= '<polyline points="'.implode(' ', $path).'" fill="none" stroke="'.$line.'" stroke-width="3.2"/>';

        foreach ($points as $i => $p) {
            $last = $i === $n - 1;
            [$x, $yy] = [$xs[$i], $y((float) $p['value'])];
            $ink = match (true) {
                $mono => '#000000', in_array($p['flag'], [null, '', 'normal'], true) => '#222222', str_contains((string) $p['flag'], 'low') => '#0B3D91', $p['flag'] === 'borderline' => '#8F4A00', default => '#C0262D',
            };
            $svg .= $last
                ? '<circle cx="'.$x.'" cy="'.$yy.'" r="15" fill="#FFFFFF" stroke="'.$ink.'" stroke-width="2.4"/><circle cx="'.$x.'" cy="'.$yy.'" r="9" fill="'.$ink.'"/>'
                : '<circle cx="'.$x.'" cy="'.$yy.'" r="8" fill="#FFFFFF" stroke="'.$line.'" stroke-width="2.8"/>';
            $wide = self::width($p['text']) * ($last ? 10.0 : 8.0) * 3.528 + 8;
            $svg .= '<rect x="'.round($x - $wide / 2, 1).'" y="'.round($yy - ($last ? 50 : 39), 1).'" width="'.round($wide, 1).'" height="'.($last ? 30 : 24).'" fill="#FFFFFF"/>' // a limit line never runs through the number
                .$text($x, $yy - ($last ? 23 : 17), $p['text'], $last ? 10.0 : 8.0, $ink, 'middle', true)
                .$rule($x, $h - $b, $x, $h - $b + 7, $grey, 1.6)
                .$text($x, $h - $b + 33, $p['date'], 7.0, $last ? '#000000' : '#444444', 'middle', $last);
        }

        return $svg.'</svg>';
    }

    /**
     * The bands that the lab's own text names, one per line or separated by ";" ("Normal: < 5.7", "Prediabetes: 5.7 - 6.4", "Diabetes: >= 6.5"). Fewer than
     * two of them, or a line that is not understood completely, gives none: nothing here is guessed.
     *
     * @return list<array{label: string, from: ?float, to: ?float}>
     */
    public static function bands(?string $text): array
    {
        $out = [];

        foreach (preg_split('/[;\r\n]+/u', trim((string) $text)) ?: [] as $part) {
            $num = '(\d+(?:\.\d+)?)';
            $unit = '\s*(?:%|[a-zA-Zµ]+\/[a-zA-Z]+)?\s*';

            if (! preg_match('~^\s*([\p{L}][\p{L} \-]{1,22}?)\s*[:=]?\s*(?:(<=|>=|<|>|≤|≥)\s*'.$num.'|'.$num.$unit.'(?:-|–|to)\s*'.$num.')'.$unit.'$~u', $part, $m)) {
                return [];
            }

            $up = in_array($m[2] ?? '', ['<', '<=', '≤'], true);
            $out[] = ($m[2] ?? '') !== ''
                ? ['label' => trim($m[1]), 'from' => $up ? null : (float) $m[3], 'to' => $up ? (float) $m[3] : null]
                : ['label' => trim($m[1]), 'from' => (float) $m[4], 'to' => (float) $m[5]];
        }

        return count($out) >= 2 ? $out : [];
    }

    /** Width of a number or a date in Noto Sans, in em (mPDF places centred SVG text a little off, so the start point is worked out here). */
    private static function width(string $s): float
    {
        return array_sum(array_map(fn (string $c) => match (true) {
            ctype_digit($c) => 0.572, $c === '.' || $c === ',' || $c === ' ' => 0.265, $c === '-' => 0.322, default => 0.6,
        }, mb_str_split($s)));
    }

    private static function number(float $v): string
    {
        return rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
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
