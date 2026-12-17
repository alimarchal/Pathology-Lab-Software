<?php

namespace App\Services\Reports\Pdf;

use App\Support\Qr\QrImage;

/**
 * Sizes the lab name in the letterhead so it never makes the header taller than the reserved top margin: the font shrinks first
 * (never below 11 pt), then the name may wrap onto a second line, and the page geometry reserves the extra line.
 */
final class HeaderFit
{
    /** Average width of one bold Noto Sans glyph in mm per pt of font size (measured on mixed-case Latin text, caps-heavy names included). */
    private const MM_PER_PT = 0.215;

    public static function qrWidthMm(?QrImage $qr): float
    {
        return $qr ? max(31.0, round($qr->sizeMm + 2, 1)) : 0.0;
    }

    /**
     * @param  array<string, mixed>  $b  style array
     * @return array{size: float, lines: int, avail: float, base: float}
     */
    public static function name(array $b, ?QrImage $qr): array
    {
        $style = $b['header_style'] ?? 'classic';
        $band = $style === 'band';
        $compact = ($b['letterhead_mode'] ?? 'full') === 'compact';
        $base = $compact ? 15.0 : ($style === 'centered' ? 17.0 : 21.0);
        $qrW = self::qrWidthMm($qr);
        $avail = $style === 'centered'
            ? 186 - $qrW
            : 190 - $qrW - (! empty($b['logo']) ? ($band ? 26 : 24) : 0) - (($b['header_right'] ?? []) !== [] ? 52 : 0) - ($band ? 6 : 2);
        $len = max(1, mb_strlen((string) ($b['lab_name'] ?? '')));
        $one = floor($avail / ($len * self::MM_PER_PT));

        if ($one >= 12) {
            return ['size' => min($base, $one), 'lines' => 1, 'avail' => $avail, 'base' => $base];
        }

        // two lines: the largest size (>= 11) whose half-length fits; a very long name keeps 11 pt and is allowed the second line only
        $two = floor(2 * $avail / ($len * self::MM_PER_PT * 1.08));

        return ['size' => max(11.0, min($base, 14.0, $two)), 'lines' => 2, 'avail' => $avail, 'base' => $base];
    }
}
