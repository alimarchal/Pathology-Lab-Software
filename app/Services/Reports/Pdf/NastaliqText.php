<?php

namespace App\Services\Reports\Pdf;

use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Real Nastaliq in a PDF. mPDF cannot shape Noto Nastaliq Urdu or Gulzar, so HarfBuzz (the shaper browsers use; command `hb-view`, Debian/Ubuntu
 * package `libharfbuzz-bin`, Homebrew `harfbuzz`) joins the letters and this class lays the words out right to left, breaks the lines and returns one
 * SVG picture per block of text: sharp vector outlines, no colour, no raster. Without the command img() returns null and the caller prints the
 * paragraph in the nearest face mPDF can shape, so a report never fails because of a font.
 *
 * Text goes to the command on standard input only: no patient text is ever written to a file or shown in the process list.
 */
final class NastaliqText
{
    private const EM = 100;

    /** mm kept free around the block */
    private const PAD = 0.6;

    /** clear space in em: between words, between a word and the sign or English word that touches it, between the ink of two lines, above the first baseline */
    private const WORD_GAP = 0.3;

    private const SIGN_GAP = 0.12;

    private const LINE_GAP = 0.18;

    private const FIRST_LINE = 1.5;

    /** the baseline is put this far down, so every glyph position is known relative to it */
    private const ASCENT = 500;

    private const ARABIC = '\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}';

    /** @var array<string, array{file: string, size: float, line: float}> catalogue id => face; size = factor on the text size around it, line = normal line spacing in em */
    private const FACES = [
        'nastaliq' => ['file' => 'nastaliq-variable.ttf', 'size' => 1.0, 'line' => 2.2],
        'gulzar' => ['file' => 'gulzar-regular.ttf', 'size' => 1.12, 'line' => 2.0],
    ];

    /**
     * The drawn blocks by name; PdfFactory hands them to mPDF as image variables. Written into the HTML they would pass its size limit
     * (pcre.backtrack_limit) and a long Urdu text would stop the whole report.
     *
     * @var array<string, string>
     */
    public static array $pictures = [];

    private static ?string $command = null;

    private static bool $looked = false;

    /** @var array<string, array{x1: float, x2: float, y1: float, y2: float, d: list<array{0: string, 1: float, 2: float}>}> shaped words of this process */
    private static array $words = [];

    public static function available(): bool
    {
        if (! self::$looked) {
            self::$looked = true;
            $set = (string) config('reports.hb_view', '');
            self::$command = $set === 'off' ? null : ($set !== '' ? (is_executable($set) ? $set : null) : (new ExecutableFinder)->find('hb-view', null, ['/usr/bin', '/usr/local/bin', '/opt/homebrew/bin']));
        }

        return self::$command !== null;
    }

    /** Forget the found command (tests, a changed setting). */
    public static function reset(): void
    {
        self::$looked = false;
        self::$command = null;
        self::$words = self::$pictures = [];
    }

    public static function handles(string $font): bool
    {
        return isset(self::FACES[$font]);
    }

    /**
     * Paragraphs under each other as ONE <img>, right aligned (or centred) in $widthMm; null when this font is not a Nastaliq one or the shaper is missing.
     *
     * @param  list<array{0: string, 1: float, 2: bool}>  $paragraphs  text, size in pt, bold
     */
    public static function img(array $paragraphs, string $font, float $widthMm, float $spacing = 1.0, bool $centre = false): ?string
    {
        $paragraphs = array_values(array_filter(array_map(fn (array $p) => [trim((string) preg_replace('/\s+/u', ' ', $p[0])), $p[1], $p[2]], $paragraphs), fn (array $p) => $p[0] !== ''));

        if ($paragraphs === [] || ! self::handles($font) || ! self::available()) {
            return null;
        }

        try {
            $paths = '';
            $y = 0.0;
            foreach ($paragraphs as [$text, $pt, $bold]) {
                [$d, $height] = self::paragraph($text, $font, $widthMm - 2 * self::PAD, $pt, $bold, $spacing, $y, $centre);
                $paths .= $d;
                $y += $height;
            }
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $y += self::PAD; // room for the letters that hang below the last line
        $svg = sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%1$.2Fmm" height="%2$.2Fmm" viewBox="0 0 %3$.1F %4$.1F"><path fill="#000000" d="%5$s"/></svg>', $widthMm, $y, $widthMm * 10, $y * 10, trim($paths));

        $name = 'urdu_'.md5($svg);
        self::$pictures[$name] = $svg;

        return sprintf('<img src="var:%s" style="width:%.2Fmm; height:%.2Fmm" />', $name, $widthMm, $y);
    }

    /**
     * One short word or phrase as a bare outline to place inside another drawing.
     *
     * @return array{0: string, 1: float, 2: float}|null path data in 1/10 mm from its top left corner, width and height; null when it cannot be drawn
     */
    public static function path(string $text, string $font, float $pt): ?array
    {
        if (trim($text) === '' || ! self::handles($font) || ! self::available()) {
            return null;
        }

        try {
            [$d, $height] = self::paragraph(trim($text), $font, 40.0, $pt, false, 1.0, 0.0, false);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        // set from the right edge of a 40 mm line: move the ink to the left edge
        preg_match_all('/-?\d+(?:\.\d+)?/', $d, $m);
        $left = INF;
        foreach ($m[0] as $n => $v) {
            $left = $n % 2 === 0 ? min($left, (float) $v) : $left;
        }

        return is_finite($left) ? [trim(self::place($d, -$left / 10, 0.0, 0.1)), 400.0 - $left, $height * 10] : null;
    }

    /**
     * Words are set by their ink, not by the widths in the font: a Nastaliq word leans over its neighbours and climbs far above its line, so the space
     * between two words and between two lines is measured from what is really drawn. Nothing is cut off and nothing touches.
     *
     * @return array{0: string, 1: float} outlines (first line at $top) and height in mm
     */
    private static function paragraph(string $text, string $font, float $widthMm, float $pt, bool $bold, float $spacing, float $top, bool $centre): array
    {
        $face = self::FACES[$font];
        $items = self::items($text);
        self::shape(array_merge(...array_column($items, 'parts')), $font, $bold);

        $em = $pt * $face['size'] * 0.3528;                  // one em of the Urdu face in mm
        $urduMm = $em / self::EM;                            // font units of the shaped words -> mm
        $latinMm = $pt * 0.3528 / self::EM;
        $space = self::WORD_GAP * $em;
        $thin = self::SIGN_GAP * $em;

        // every item: its glyph runs with their x from the item's right edge (negative = to the left), its ink width and its reach up and down
        $set = array_map(function (array $item) use ($font, $bold, $urduMm, $latinMm, $thin): array {
            $x = 0.0;
            $up = $down = 0.0;
            $runs = [];
            foreach ($item['parts'] as $p => [$word, $latin]) {
                $s = self::$words[self::key($word, $latin, $font, $bold)];
                $k = $latin ? $latinMm : $urduMm;
                $x -= $p > 0 ? $thin : 0.0;
                $runs[] = [$s['d'], $x - $s['x2'] * $k, $k];
                $x -= ($s['x2'] - $s['x1']) * $k;
                $up = max($up, -$s['y1'] * $k);
                $down = max($down, $s['y2'] * $k);
            }

            return ['runs' => $runs, 'w' => -$x, 'up' => $up, 'down' => $down];
        }, $items);

        $lines = [[]];
        $x = 0.0;
        foreach ($set as $item) {
            $n = count($lines) - 1;
            if ($lines[$n] !== [] && $x + $space + $item['w'] > $widthMm) {
                $lines[] = [];
                $n++;
                $x = 0.0;
            }
            $x += ($lines[$n] === [] ? 0.0 : $space) + $item['w'];
            $lines[$n][] = $item;
        }

        $paths = '';
        $base = $top;
        $below = 0.0;
        foreach ($lines as $n => $line) {
            $up = max(array_column($line, 'up'));
            // the lab's line spacing, and more where a tall word needs it
            $base += max($n === 0 ? self::FIRST_LINE * $em : $face['line'] * $em * $spacing, $below + $up + self::LINE_GAP * $em);
            $below = max(array_column($line, 'down'));
            $free = $widthMm - array_sum(array_column($line, 'w')) - $space * (count($line) - 1);
            $right = self::PAD + $widthMm - ($centre ? max(0.0, $free) / 2 : 0.0);
            foreach ($line as $item) {
                foreach ($item['runs'] as [$glyphs, $x, $k]) {
                    foreach ($glyphs as [$d, $gx, $gy]) {
                        $paths .= self::place($d, $right + $x + $gx * $k, $base + $gy * $k, $k);
                    }
                }
                $right -= $item['w'] + $space;
            }
        }

        return [$paths, $base + max($below, 0.45 * $em) - $top];
    }

    /**
     * The words in reading order, each a list of parts from right to left. English words that follow each other, and a number with its unit, stay
     * together as one left-to-right part; punctuation around them belongs to the Urdu line. Every value of a list is its own item, so "Hb 10.6، 12.4"
     * is read right to left in the order it was written.
     *
     * @return list<array{parts: list<array{0: string, 1: bool}>}> part = [text, latin]
     */
    private static function items(string $text): array
    {
        $out = [];
        $open = false;

        foreach (explode(' ', $text) as $token) {
            if (preg_match('/['.self::ARABIC.']/u', (string) preg_replace('/[،؛؟۔]/u', '', $token)) || ! preg_match('/[\p{L}\p{N}]/u', $token)) {
                $out[] = ['parts' => self::mixed($token)];
                $open = false;

                continue;
            }

            preg_match('/^([(\[«"]*)(.*?)([)\]»"،؛؟۔:;,.]*)$/us', $token, $m);
            [$before, $core, $after] = [$m[1], $m[2], $m[3]];
            $last = count($out) - 1;
            $words = $open && $before === '' ? (string) $out[$last]['parts'][array_key_last($out[$last]['parts'])][0] : '';

            // join to the English word before it; a long phrase may still break over two lines
            if ($words !== '' && mb_strlen($words) + mb_strlen($core) < 24) {
                $out[$last]['parts'][array_key_last($out[$last]['parts'])][0] = $words.' '.$core;
            } else {
                $out[] = ['parts' => array_merge($before === '' ? [] : [[$before, false]], [[$core, true]])];
                $last = count($out) - 1;
            }
            if ($after !== '') {
                $out[$last]['parts'][] = [$after, false];
            }
            $open = $after === '';
        }

        return $out;
    }

    /** A word such as "HCT(کم)،": its Latin and Urdu parts, right to left. @return list<array{0: string, 1: bool}> */
    private static function mixed(string $token): array
    {
        $parts = preg_split('/([A-Za-z0-9][A-Za-z0-9.%\/^+\-]*)/u', $token, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [$token];

        return array_map(fn (string $p) => [$p, preg_match('/^[A-Za-z0-9]/', $p) === 1], $parts);
    }

    private static function key(string $word, bool $latin, string $font, bool $bold): string
    {
        return ($latin ? 'latin' : $font).($bold ? 'b' : 'r').$word;
    }

    /** @param  list<array{0: string, 1: bool}>  $parts */
    private static function shape(array $parts, string $font, bool $bold): void
    {
        foreach ([false, true] as $latin) {
            $todo = [];
            foreach ($parts as [$word, $isLatin]) {
                if ($isLatin === $latin && ! isset(self::$words[self::key($word, $latin, $font, $bold)])) {
                    $todo[$word] = true;
                }
            }
            if ($todo !== []) {
                self::run(array_map(strval(...), array_keys($todo)), $latin, $font, $bold);
            }
        }
    }

    /** One call for all the words, one word per line. @param  list<string>  $words */
    private static function run(array $words, bool $latin, string $font, bool $bold): void
    {
        $file = resource_path('fonts/'.($latin ? ($bold ? 'NotoSans-Bold.ttf' : 'NotoSans-Regular.ttf') : 'urdu/'.self::FACES[$font]['file']));
        $common = ['--font-file='.$file, '--text-file=-', '--direction='.($latin ? 'ltr' : 'rtl'), '--script='.($latin ? 'latn' : 'arab'), '--language='.($latin ? 'en' : 'ur')];
        if (! $latin && $font === 'nastaliq') {
            $common[] = '--variations=wght='.($bold ? 700 : 400);
        }

        $input = implode("\n", $words)."\n";
        $svg = self::call('hb-view', [...$common, '--output-format=svg', '--font-size='.self::EM, '--margin=0', '--font-extents='.self::ASCENT.',-'.self::ASCENT.',0'], $input);
        $glyphs = [];
        preg_match_all('~<g id="(glyph-[\d-]+)">\s*<path[^>]*? d="([^"]*)"~s', $svg, $m, PREG_SET_ORDER);
        foreach ($m as $g) {
            $glyphs[$g[1]] = trim($g[2]);
        }

        // one group of glyphs per input line; anything else means an output format we do not know: print with the other face instead
        preg_match_all('~<g fill=[^>]*>(.*?)</g>~s', (string) strstr($svg, '</defs>'), $groups);
        if (count($groups[1]) !== count($words)) {
            throw new RuntimeException('Unexpected output of the Urdu text shaper.');
        }

        $rows = [];
        foreach ($groups[1] as $group) {
            preg_match_all('~<use xlink:href="#(glyph-[\d-]+)" x="([-\d.]+)" y="([-\d.]+)"~', $group, $m, PREG_SET_ORDER);
            $rows[] = array_values(array_map(fn (array $u) => [$glyphs[$u[1]], (float) $u[2], (float) $u[3] - self::ASCENT], array_filter($m, fn (array $u) => ($glyphs[$u[1]] ?? '') !== '')));
        }
        foreach ($words as $i => $word) {
            self::$words[self::key($word, $latin, $font, $bold)] = self::ink($rows[$i]);
        }
    }

    /**
     * The box that a word's outlines fill, in font units around its baseline.
     *
     * @param  list<array{0: string, 1: float, 2: float}>  $glyphs
     * @return array{x1: float, x2: float, y1: float, y2: float, d: list<array{0: string, 1: float, 2: float}>}
     */
    private static function ink(array $glyphs): array
    {
        $x = $y = [];
        foreach ($glyphs as [$d, $gx, $gy]) {
            preg_match_all('/-?\d+(?:\.\d+)?/', $d, $m);
            foreach ($m[0] as $n => $v) {
                $n % 2 === 0 ? $x[] = (float) $v + $gx : $y[] = (float) $v + $gy;
            }
        }

        return ['x1' => $x === [] ? 0.0 : min($x), 'x2' => $x === [] ? 0.0 : max($x), 'y1' => $y === [] ? 0.0 : min($y), 'y2' => $y === [] ? 0.0 : max($y), 'd' => $glyphs];
    }

    /** @param  list<string>  $args */
    private static function call(string $program, array $args, string $input): string
    {
        $p = new Process([dirname((string) self::$command).'/'.$program, ...$args], input: $input, timeout: 10);
        $p->mustRun();

        return $p->getOutput();
    }

    /** Move and scale one outline into the page's 1/10 mm units. */
    private static function place(string $d, float $x, float $y, float $k): string
    {
        $n = 0;

        return preg_replace_callback('/-?\d+(?:\.\d+)?/', function (array $m) use (&$n, $x, $y, $k): string {
            $v = ((float) $m[0] * $k + ($n++ % 2 === 0 ? $x : $y)) * 10;

            return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
        }, $d).' ';
    }
}
