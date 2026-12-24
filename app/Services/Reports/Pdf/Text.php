<?php

namespace App\Services\Reports\Pdf;

use App\Support\Fonts\UrduFonts;

/** Escaping for the PDF templates. Arabic-script runs (Urdu names, narrative text) are wrapped so mPDF picks the Naskh font and RTL order. */
final class Text
{
    /** An empty picture: holds a height open where mPDF ignores an empty block. */
    public const BLANK = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxMCAxMCIgd2lkdGg9IjEwIiBoZWlnaHQ9IjEwIj48cmVjdCB3aWR0aD0iMTAiIGhlaWdodD0iMTAiIGZpbGw9Im5vbmUiLz48L3N2Zz4=';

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

    /**
     * A line of Urdu with English terms and numbers inside (AI text), for a cell with dir="rtl". The Urdu letters only get their font: no `dir` on
     * the runs, so the whole line is ordered once, by the normal bidi rules. A `dir` on every run cuts the line into islands and mPDF then prints
     * "Hb 10.6، 12.4، اب 11" with the values in the wrong places.
     */
    public static function urdu(mixed $value): string
    {
        $s = (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', trim((string) $value));
        // a value and its unit stay on one line
        $s = (string) preg_replace('~(\d) (?=(?:%|[a-zµ]{1,4}/[a-zA-Z]{1,3}\b|fL\b|pg\b|x?10\^))~u', "$1\u{00A0}", $s);
        $s = htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return (string) preg_replace('/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}\x{200C}\x{200D}]+(?: [\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}\x{200C}\x{200D}]+)*/u', '<span class="ur">$0</span>', $s);
    }

    /**
     * A right-to-left block: real Nastaliq when that is the lab's font and the server can shape it, else one urdu() line per paragraph.
     *
     * @param  list<array{0: string, 1: float, 2: bool}>  $paragraphs  text (line breaks start a new paragraph), size in pt, bold
     * @param  array<string, mixed>  $style
     */
    public static function urduBlock(array $paragraphs, array $style, float $widthMm, string $align = 'right'): string
    {
        $lines = [];
        foreach ($paragraphs as [$text, $pt, $bold]) {
            foreach (preg_split('/\R/u', trim($text)) ?: [] as $line) {
                $lines[] = [$line, $pt, $bold];
            }
        }

        return NastaliqText::img($lines, (string) ($style['urdu_font'] ?? ''), $widthMm, UrduFonts::spacing(), $align === 'center')
            ?? implode('', array_map(fn (array $l) => '<div style="text-align:'.$align.'">'.($l[2] ? '<b>'.self::urdu($l[0]).'</b>' : self::urdu($l[0])).'</div>', $lines));
    }

    /** True when a text is mainly Urdu: it reads from the right even when it holds a few English terms or numbers. */
    public static function mostlyUrdu(mixed $value): bool
    {
        $urdu = preg_match_all('/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', (string) $value);

        return $urdu > 0 && $urdu > preg_match_all('/[A-Za-z]/', (string) $value);
    }

    /** A mainly Urdu text that also holds English or brackets, as right-to-left lines ("... ہے۔ (Hb low)" keeps the bracket at the end of the sentence). */
    public static function rtlLines(mixed $value): string
    {
        return implode('', array_map(fn (string $l) => '<div>'.self::urdu($l).'</div>', preg_split('/\R/u', (string) $value) ?: ['']));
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
