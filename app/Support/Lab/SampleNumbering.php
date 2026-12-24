<?php

namespace App\Support\Lab;

use Carbon\CarbonInterface;

/**
 * Pure rules of tube numbering (no database): the format template, its validation, rendering and the sequence period.
 *
 * Template tokens: {BRANCH} branch code, {YY} / {YYYY} year, {MM} month, {DD} day, {SEQ:n} the running number padded to n digits.
 * Everything else must be A-Z, 0-9, "-" or "/" (the characters every analyzer accepts in a sample ID).
 */
final class SampleNumbering
{
    public const MODES = ['auto', 'manual', 'auto_or_scan'];

    public const RESETS = ['never', 'yearly', 'monthly', 'daily'];

    /** Same as the stock format used before numbering became configurable: S + branch code + 2-digit year + 7-digit running number, restarting every year. */
    public const DEFAULTS = ['mode' => 'auto', 'format' => 'S{BRANCH}{YY}{SEQ:7}', 'reset' => 'yearly', 'start' => 1, 'use_type_prefix' => false, 'type_prefixes' => []];

    /** A tube created while the lab types barcodes by hand has no number until it is collected; this marks that state. */
    public const PLACEHOLDER_PREFIX = 'TMP-';

    private const TOKEN = '/\{(BRANCH|YY|YYYY|MM|DD|SEQ:[1-9])\}/';

    private const FORMAT_OK = '/^(?:[A-Z0-9\-\/]|\{(?:BRANCH|YY|YYYY|MM|DD|SEQ:[1-9])\})+$/';

    /** Longest number we accept (the column holds 40); analyzers usually allow less, see analyzerLimit(). */
    public static function maxLength(): int
    {
        return (int) config('lab.sample_numbering.max_length', 30);
    }

    /** Sample-ID length most analyzers accept over HL7 / ASTM; longer numbers are allowed but warned about. */
    public static function analyzerLimit(): int
    {
        return (int) config('lab.sample_numbering.analyzer_limit', 20);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array{mode: string, format: string, reset: string, start: int, use_type_prefix: bool, type_prefixes: array<string, string>}
     */
    public static function normalize(array $in): array
    {
        $d = self::DEFAULTS;
        $prefixes = [];
        foreach ((array) ($in['type_prefixes'] ?? []) as $id => $p) {
            $p = strtoupper(trim((string) $p));
            if ($p !== '') {
                $prefixes[(string) $id] = $p;
            }
        }

        return [
            'mode' => in_array($in['mode'] ?? null, self::MODES, true) ? $in['mode'] : $d['mode'],
            'format' => strtoupper(trim((string) ($in['format'] ?? $d['format']))) ?: $d['format'],
            'reset' => in_array($in['reset'] ?? null, self::RESETS, true) ? $in['reset'] : $d['reset'],
            'start' => max(1, (int) ($in['start'] ?? 1)),
            'use_type_prefix' => (bool) ($in['use_type_prefix'] ?? false),
            'type_prefixes' => $prefixes,
        ];
    }

    /**
     * @param  array<string, mixed>  $s  normalized settings
     * @return array{errors: array<string, string>, warnings: list<string>, max_length: int}
     */
    public static function check(array $s, int $longestBranchCode = 6): array
    {
        $errors = [];
        $warnings = [];
        $f = (string) $s['format'];

        if (! preg_match(self::FORMAT_OK, $f)) {
            $errors['format'] = 'Use only letters A-Z, digits 0-9, "-" and "/" next to the tokens {BRANCH} {YY} {YYYY} {MM} {DD} {SEQ:n}.';
        } elseif (preg_match_all('/\{SEQ:[1-9]\}/', $f) !== 1) {
            $errors['format'] = 'The format needs exactly one running number, for example {SEQ:4}.';
        } else {
            $date = fn (string ...$t) => count(array_filter($t, fn ($x) => str_contains($f, '{'.$x.'}'))) > 0;
            $needs = match ($s['reset']) {
                'yearly' => ($date('YY', 'YYYY')) ? null : 'Add {YY} or {YYYY} so numbers do not repeat after the yearly restart.',
                'monthly' => ($date('YY', 'YYYY') && $date('MM')) ? null : 'Add the year and {MM} so numbers do not repeat after the monthly restart.',
                'daily' => ($date('YY', 'YYYY') && $date('MM') && $date('DD')) ? null : 'Add the year, {MM} and {DD} so numbers do not repeat after the daily restart.',
                default => null,
            };
            if ($needs !== null) {
                $errors['format'] = $needs;
            }
        }

        foreach ($s['type_prefixes'] as $p) {
            if (! preg_match('/^[A-Z0-9]{1,3}$/', (string) $p)) {
                $errors['type_prefixes'] = 'A tube-type prefix is 1 to 3 letters or digits.';
                break;
            }
        }

        $len = isset($errors['format']) ? 0 : self::longest($s, $longestBranchCode);
        if ($len > self::maxLength()) {
            $errors['format'] = 'The longest number would be '.$len.' characters; the limit is '.self::maxLength().'.';
        } elseif ($len > self::analyzerLimit()) {
            $warnings[] = 'The longest number is '.$len.' characters; many analyzers accept only '.self::analyzerLimit().' in the sample ID. Check your analyzer before using it.';
        }

        return ['errors' => $errors, 'warnings' => $warnings, 'max_length' => $len];
    }

    /** @param  array<string, mixed>  $s */
    public static function longest(array $s, int $branchCodeLength): int
    {
        $maxType = $s['use_type_prefix'] ? max(array_map('strlen', array_values($s['type_prefixes'])) ?: [0]) : 0;
        $pad = preg_match('/\{SEQ:([1-9])\}/', (string) $s['format'], $m) ? (int) $m[1] : 0;
        $f = (string) $s['format'];
        $lit = strlen(preg_replace(self::TOKEN, '', $f));
        $tokens = substr_count($f, '{YYYY}') * 4 + substr_count($f, '{YY}') * 2 + substr_count($f, '{MM}') * 2 + substr_count($f, '{DD}') * 2 + substr_count($f, '{BRANCH}') * $branchCodeLength;

        return $lit + $tokens + max($pad, 1) + $maxType;
    }

    /** Render one number. $at must already be in the lab's time zone. */
    public static function render(string $format, string $branchCode, CarbonInterface $at, int $seq, string $typePrefix = ''): string
    {
        $branch = preg_replace('/[^A-Z0-9\-]/', '', strtoupper($branchCode)) ?? '';
        $out = preg_replace_callback(self::TOKEN, fn ($m) => match (true) {
            $m[1] === 'BRANCH' => $branch,
            $m[1] === 'YY' => $at->format('y'),
            $m[1] === 'YYYY' => $at->format('Y'),
            $m[1] === 'MM' => $at->format('m'),
            $m[1] === 'DD' => $at->format('d'),
            default => str_pad((string) $seq, (int) substr($m[1], 4), '0', STR_PAD_LEFT),
        }, $format);

        return strtoupper($typePrefix).$out;
    }

    /**
     * Which counter row a number is drawn from: [type, year] of number_sequences. Yearly keeps the original row (type "sample", year = the year),
     * so counters that ran before numbering was configurable simply continue. Monthly / daily carry the period in `type` (the year column is a smallint).
     *
     * @return array{0: string, 1: int}
     */
    public static function counterKey(string $reset, CarbonInterface $at): array
    {
        return match ($reset) {
            'never' => ['sample', 0],
            'monthly' => ['sample:'.$at->format('Ym'), 0],
            'daily' => ['sample:'.$at->format('Ymd'), 0],
            default => ['sample', (int) $at->format('Y')],
        };
    }

    /** A tube barcode typed or scanned by hand: analyzer-safe characters only, 3 to maxLength(), and never the reserved placeholder. */
    public static function manualProblem(string $code): ?string
    {
        if (! preg_match('/^[A-Z0-9][A-Z0-9\-\/]*$/', $code)) {
            return 'Use only letters A-Z, digits 0-9, "-" and "/" in a tube barcode.';
        }

        if (strlen($code) < 3 || strlen($code) > self::maxLength()) {
            return 'A tube barcode is 3 to '.self::maxLength().' characters.';
        }

        if (self::isPlaceholder($code)) {
            return 'That prefix is reserved.';
        }

        return null;
    }

    public static function isPlaceholder(?string $code): bool
    {
        return $code !== null && str_starts_with($code, self::PLACEHOLDER_PREFIX);
    }

    public static function placeholder(): string
    {
        return self::PLACEHOLDER_PREFIX.strtoupper(bin2hex(random_bytes(6)));
    }
}
