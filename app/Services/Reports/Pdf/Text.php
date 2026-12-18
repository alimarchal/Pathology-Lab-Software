<?php

namespace App\Services\Reports\Pdf;

/** Escaping for the PDF templates. Arabic-script runs (Urdu names, narrative text) are wrapped so mPDF picks the Naskh font and RTL order. */
final class Text
{
    public static function e(mixed $value): string
    {
        $s = htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        if (! preg_match('/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', $s)) {
            return $s;
        }

        // a run = Arabic-script letters, joined by spaces/digits/Arabic punctuation between them
        return (string) preg_replace_callback(
            '/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}\x{200C}\x{200D}]+(?:[\s\x{0660}-\x{0669}\x{06F0}-\x{06F9}\x{060C}\x{061B}\x{061F}\x{200C}\x{200D}]+[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}\x{200C}\x{200D}]+)*/u',
            fn (array $m) => '<span class="ur" dir="rtl">'.$m[0].'</span>',
            $s,
        );
    }

    /** A unit for a narrow table cell: escaped, with a zero-width break opportunity after "/" so "million/ejaculate" wraps instead of running into the next column. */
    public static function unit(mixed $value): string
    {
        return str_replace('/', '/&#8203;', self::e($value));
    }

    /** Flag word with a direction arrow that still reads on a black-and-white printout ("High ▲", "Low ▼"). */
    public static function flagWord(?string $word, bool $short = false): string
    {
        $word = trim((string) $word);

        if ($word === '') {
            return '';
        }

        $arrow = match (true) {
            str_contains($word, 'CRITICAL') => '',
            str_contains($word, 'High') || str_contains($word, 'HIGH') => ' '.Arrow::img('up', 1.9),
            str_contains($word, 'Low') || str_contains($word, 'LOW') => ' '.Arrow::img('down', 1.9),
            default => '',
        };

        if ($short) {
            $word = match (true) {
                str_starts_with($word, 'CRITICAL HIGH') => 'C-H',
                str_starts_with($word, 'CRITICAL LOW') => 'C-L',
                $word === 'High' => 'H',
                $word === 'Low' => 'L',
                $word === 'Borderline' => 'B',
                $word === 'Abnormal' => 'A',
                default => $word,
            };
        }

        return self::e($word).$arrow;
    }

    /** Escape and keep line breaks. */
    public static function nl2br(mixed $value): string
    {
        // escape line by line: e() wraps an Arabic-script run (which may span a line break) in <span dir="rtl">, and a <br> inside such a span
        // makes mPDF fail with "Undefined array key 0" once the cell holds more than one bidi span
        return implode("<br />\n", array_map(self::e(...), preg_split('/\R/u', (string) $value) ?: ['']));
    }

    /** Only a 6-digit #rrggbb colour ever reaches the CSS. */
    public static function colour(?string $value, string $fallback = '#0B5FA5'): string
    {
        return is_string($value) && preg_match('/^#[0-9A-Fa-f]{6}$/', $value) ? strtoupper($value) : $fallback;
    }

    /** Mix a #rrggbb colour with white (0..1 = share of the original colour). */
    public static function tint(string $hex, float $share): string
    {
        $r = hexdec(substr($hex, 1, 2));
        $g = hexdec(substr($hex, 3, 2));
        $b = hexdec(substr($hex, 5, 2));
        $mix = fn (int $c) => (int) round($c * $share + 255 * (1 - $share));

        return sprintf('#%02X%02X%02X', $mix($r), $mix($g), $mix($b));
    }
}
