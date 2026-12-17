<?php

namespace App\Support\Qr;

use InvalidArgumentException;

/**
 * Minimal QR Code encoder (ISO/IEC 18004): byte mode, error-correction level M, versions 1-10 (up to 213 bytes), automatic mask choice.
 * Self-contained on purpose (no Composer package, no network): the report engine only ever encodes a short verification URL.
 * Output is a boolean module matrix or a crisp PNG (nearest-neighbour scaling, so it prints sharp on a laser printer).
 */
final class QrCode
{
    /** version => [ecc codewords per block, [[blocks, data codewords per block], ...]] for level M */
    private const BLOCKS = [
        1 => [10, [[1, 16]]], 2 => [16, [[1, 28]]], 3 => [26, [[1, 44]]], 4 => [18, [[2, 32]]], 5 => [24, [[2, 43]]],
        6 => [16, [[4, 27]]], 7 => [18, [[4, 31]]], 8 => [22, [[2, 38], [2, 39]]], 9 => [22, [[3, 36], [2, 37]]], 10 => [26, [[4, 43], [1, 44]]],
    ];

    private const ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50]];

    /** @var list<int> */
    private static array $exp = [];

    /** @var list<int> */
    private static array $log = [];

    /** @var list<list<bool>> */
    private array $m = [];

    /** @var list<list<bool>> */
    private array $fn = [];

    private int $size;

    private function __construct(private readonly int $version, string $data)
    {
        $this->size = 17 + 4 * $version;
        $this->m = array_fill(0, $this->size, array_fill(0, $this->size, false));
        $this->fn = $this->m;
        $this->drawFunctionPatterns();
        $this->drawCodewords($this->interleave($this->dataCodewords($data)));

        $best = 0;
        $bestScore = PHP_INT_MAX;

        for ($mask = 0; $mask < 8; $mask++) {
            $this->applyMask($mask);
            $this->drawFormat($mask);
            $score = $this->penalty();

            if ($score < $bestScore) {
                [$best, $bestScore] = [$mask, $score];
            }

            $this->applyMask($mask); // undo
        }

        $this->applyMask($best);
        $this->drawFormat($best);
    }

    public static function encode(string $data): self
    {
        $len = strlen($data);

        for ($v = 1; $v <= 10; $v++) {
            if ($len <= self::capacity($v)) {
                self::tables();

                return new self($v, $data);
            }
        }

        throw new InvalidArgumentException("QR payload of {$len} bytes does not fit (max 213).");
    }

    public static function capacity(int $version): int
    {
        [, $groups] = self::BLOCKS[$version];
        $data = array_sum(array_map(fn ($g) => $g[0] * $g[1], $groups));

        return $data - ($version >= 10 ? 3 : 2);
    }

    /** @return list<list<bool>> true = dark module */
    public function matrix(): array
    {
        return $this->m;
    }

    public function size(): int
    {
        return $this->size;
    }

    /** PNG bytes, $scale pixels per module, $quiet modules of white border. */
    public function png(int $scale = 8, int $quiet = 0): string
    {
        $px = ($this->size + 2 * $quiet) * $scale;
        $im = imagecreate($px, $px);
        $white = imagecolorallocate($im, 255, 255, 255);
        $black = imagecolorallocate($im, 0, 0, 0);
        imagefill($im, 0, 0, $white);

        foreach ($this->m as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    imagefilledrectangle($im, ($x + $quiet) * $scale, ($y + $quiet) * $scale, ($x + $quiet + 1) * $scale - 1, ($y + $quiet + 1) * $scale - 1, $black);
                }
            }
        }

        ob_start();
        imagepng($im, null, 9);

        return (string) ob_get_clean();
    }

    public function dataUri(int $scale = 8, int $quiet = 0): string
    {
        return 'data:image/png;base64,'.base64_encode($this->png($scale, $quiet));
    }

    // ---- codewords -------------------------------------------------------------------------------------------------

    /** @return list<int> */
    private function dataCodewords(string $data): array
    {
        $bits = '0100'.str_pad(decbin(strlen($data)), $this->version >= 10 ? 16 : 8, '0', STR_PAD_LEFT);

        foreach (str_split($data) as $ch) {
            $bits .= str_pad(decbin(ord($ch)), 8, '0', STR_PAD_LEFT);
        }

        [, $groups] = self::BLOCKS[$this->version];
        $capacityBits = 8 * array_sum(array_map(fn ($g) => $g[0] * $g[1], $groups));
        $bits .= str_repeat('0', min(4, $capacityBits - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);

        $cw = array_map('bindec', str_split($bits, 8));

        for ($pad = 0xEC; count($cw) < $capacityBits / 8; $pad ^= 0xEC ^ 0x11) {
            $cw[] = $pad;
        }

        return $cw;
    }

    /**
     * @param  list<int>  $data
     * @return list<int>
     */
    private function interleave(array $data): array
    {
        [$eccLen, $groups] = self::BLOCKS[$this->version];
        $blocks = [];
        $offset = 0;

        foreach ($groups as [$count, $len]) {
            for ($i = 0; $i < $count; $i++) {
                $chunk = array_slice($data, $offset, $len);
                $offset += $len;
                $blocks[] = ['data' => $chunk, 'ecc' => $this->reedSolomon($chunk, $eccLen)];
            }
        }

        $out = [];
        $max = max(array_map(fn ($b) => count($b['data']), $blocks));

        for ($i = 0; $i < $max; $i++) {
            foreach ($blocks as $b) {
                if (isset($b['data'][$i])) {
                    $out[] = $b['data'][$i];
                }
            }
        }

        for ($i = 0; $i < $eccLen; $i++) {
            foreach ($blocks as $b) {
                $out[] = $b['ecc'][$i];
            }
        }

        return $out;
    }

    private static function tables(): void
    {
        if (self::$exp !== []) {
            return;
        }

        $x = 1;

        for ($i = 0; $i < 255; $i++) {
            self::$exp[$i] = $x;
            self::$log[$x] = $i;
            $x <<= 1;

            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }

        for ($i = 255; $i < 512; $i++) {
            self::$exp[$i] = self::$exp[$i - 255];
        }
    }

    private static function mul(int $a, int $b): int
    {
        return ($a === 0 || $b === 0) ? 0 : self::$exp[self::$log[$a] + self::$log[$b]];
    }

    /**
     * @param  list<int>  $data
     * @return list<int>
     */
    private function reedSolomon(array $data, int $degree): array
    {
        $gen = [1];

        for ($i = 0; $i < $degree; $i++) {
            $next = array_fill(0, count($gen) + 1, 0);

            foreach ($gen as $j => $c) {
                $next[$j] ^= $c;
                $next[$j + 1] ^= self::mul($c, self::$exp[$i]);
            }

            $gen = $next;
        }

        // $gen is monic with coefficients from x^degree down to x^0 order reversed above; long division
        $rem = array_fill(0, $degree, 0);

        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($rem);
            $rem[] = 0;

            for ($i = 0; $i < $degree; $i++) {
                $rem[$i] ^= self::mul($gen[$i + 1], $factor);
            }
        }

        return $rem;
    }

    // ---- drawing ---------------------------------------------------------------------------------------------------

    private function set(int $x, int $y, bool $dark): void
    {
        $this->m[$y][$x] = $dark;
        $this->fn[$y][$x] = true;
    }

    private function drawFunctionPatterns(): void
    {
        $n = $this->size;

        for ($i = 0; $i < $n; $i++) {
            $this->set(6, $i, $i % 2 === 0);
            $this->set($i, 6, $i % 2 === 0);
        }

        foreach ([[3, 3], [$n - 4, 3], [3, $n - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;

                    if ($x >= 0 && $x < $n && $y >= 0 && $y < $n) {
                        $d = max(abs($dx), abs($dy));
                        $this->set($x, $y, $d !== 2 && $d !== 4);
                    }
                }
            }
        }

        $pos = self::ALIGN[$this->version];
        $last = count($pos) - 1;

        foreach ($pos as $i => $cy) {
            foreach ($pos as $j => $cx) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue;
                }

                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->set($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }

        $this->drawFormat(0); // reserves the format areas (rewritten with the real mask later)

        if ($this->version >= 7) {
            $rem = $this->version;

            for ($i = 0; $i < 12; $i++) {
                $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            }

            $bits = ($this->version << 12) | $rem;

            for ($i = 0; $i < 18; $i++) {
                $dark = (($bits >> $i) & 1) === 1;
                $a = $n - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->set($a, $b, $dark);
                $this->set($b, $a, $dark);
            }
        }
    }

    private function drawFormat(int $mask): void
    {
        $n = $this->size;
        $data = (0 << 3) | $mask; // level M = 00
        $rem = $data;

        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }

        $bits = (($data << 10) | $rem) ^ 0x5412;
        $bit = fn (int $i) => (($bits >> $i) & 1) === 1;

        for ($i = 0; $i <= 5; $i++) {
            $this->set(8, $i, $bit($i));
        }

        $this->set(8, 7, $bit(6));
        $this->set(8, 8, $bit(7));
        $this->set(7, 8, $bit(8));

        for ($i = 9; $i < 15; $i++) {
            $this->set(14 - $i, 8, $bit($i));
        }

        for ($i = 0; $i < 8; $i++) {
            $this->set($n - 1 - $i, 8, $bit($i));
        }

        for ($i = 8; $i < 15; $i++) {
            $this->set(8, $n - 15 + $i, $bit($i));
        }

        $this->set(8, $n - 8, true);
    }

    /** @param  list<int>  $codewords */
    private function drawCodewords(array $codewords): void
    {
        $n = $this->size;
        $i = 0;
        $total = count($codewords) * 8;

        for ($right = $n - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }

            for ($vert = 0; $vert < $n; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $n - 1 - $vert : $vert;

                    if (! $this->fn[$y][$x] && $i < $total) {
                        $this->m[$y][$x] = ((($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1);
                        $i++;
                    }
                }
            }
        }
    }

    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };

                if ($invert && ! $this->fn[$y][$x]) {
                    $this->m[$y][$x] = ! $this->m[$y][$x];
                }
            }
        }
    }

    private function penalty(): int
    {
        $n = $this->size;
        $score = 0;
        $dark = 0;

        for ($pass = 0; $pass < 2; $pass++) {
            for ($a = 0; $a < $n; $a++) {
                $line = [];

                for ($b = 0; $b < $n; $b++) {
                    $line[] = $pass === 0 ? $this->m[$a][$b] : $this->m[$b][$a];
                }

                // rule 1: runs of 5+
                $run = 1;

                for ($b = 1; $b < $n; $b++) {
                    if ($line[$b] === $line[$b - 1]) {
                        $run++;

                        if ($run === 5) {
                            $score += 3;
                        } elseif ($run > 5) {
                            $score++;
                        }
                    } else {
                        $run = 1;
                    }
                }

                // rule 3: 1:1:3:1:1 finder-like patterns with 4 light modules on a side
                $s = implode('', array_map(fn ($v) => $v ? '1' : '0', $line));
                $score += 40 * (substr_count($s, '10111010000') + substr_count($s, '00001011101'));

                if ($pass === 0) {
                    $dark += substr_count($s, '1');
                }
            }
        }

        // rule 2: 2x2 blocks
        for ($y = 0; $y < $n - 1; $y++) {
            for ($x = 0; $x < $n - 1; $x++) {
                $c = $this->m[$y][$x];

                if ($c === $this->m[$y][$x + 1] && $c === $this->m[$y + 1][$x] && $c === $this->m[$y + 1][$x + 1]) {
                    $score += 3;
                }
            }
        }

        // rule 4: dark/light balance
        $total = $n * $n;
        $k = (int) ceil(abs($dark * 20 - $total * 10) / $total) - 1;

        return $score + max(0, $k) * 10;
    }
}
