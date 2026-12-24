<?php

namespace App\Support\Ai;

/**
 * Quality guard for model-written Urdu (addendum 17b): broken Urdu is regenerated once or hidden, never shown.
 * Checks: Arabic-script share of the letters, length against the English twin, forbidden scripts / replacement characters /
 * degenerate repetition, and that the Latin medical term (parameter code) of a finding is kept inline.
 */
final class UrduGuard
{
    public const MIN_SCRIPT_RATIO = 0.45;

    /** One short line full of drug, enzyme and code names is still good Urdu: the terms are asked for in English. */
    public const MIN_SCRIPT_RATIO_LINE = 0.3;

    /** @return list<string> problems; empty = acceptable */
    public static function check(string $urdu, string $english, ?string $requiredTerm = null, float $minRatio = self::MIN_SCRIPT_RATIO): array
    {
        $problems = [];
        $urdu = trim($urdu);

        if ($urdu === '') {
            return ['empty'];
        }

        $letters = preg_match_all('/\p{L}/u', $urdu);
        $arabic = preg_match_all('/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', $urdu);

        if ($letters === 0 || $arabic / max($letters, 1) < $minRatio) {
            $problems[] = 'script_ratio';
        }

        $len = mb_strlen($urdu);
        $enLen = mb_strlen(trim($english));

        if ($len < 12 || ($enLen >= 40 && $len < $enLen * 0.3) || ($enLen > 0 && $len > $enLen * 4 + 40)) {
            $problems[] = 'length';
        }

        if (preg_match('/[\x{0900}-\x{097F}\x{4E00}-\x{9FFF}\x{3040}-\x{30FF}\x{FFFD}]/u', $urdu) || preg_match('/(.)\1{7,}/us', $urdu) || preg_match('/```|^\s*[{\[]/u', $urdu)) {
            $problems[] = 'garbled';
        }

        if ($requiredTerm !== null && $requiredTerm !== '' && stripos(self::plain($urdu), self::plain($requiredTerm)) === false) {
            $problems[] = 'missing_term:'.$requiredTerm;
        }

        return $problems;
    }

    /** RDWCV, RDW-CV and "RDW CV" are the same term. */
    private static function plain(string $s): string
    {
        return (string) preg_replace('/[\s\-_.\/]+/u', '', $s);
    }

    /**
     * Every Urdu text of a schema-valid analysis against its English twin; each finding must keep its parameter code inline.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public static function checkAnalysis(array $data): array
    {
        $problems = [];
        $add = function (string $where, array $found) use (&$problems): void {
            foreach ($found as $p) {
                $problems[] = "{$where}: {$p}";
            }
        };

        $add('summary_ur', self::check((string) ($data['summary_ur'] ?? ''), (string) ($data['summary_en'] ?? '')));

        if (isset($data['urgency_text'])) {
            $add('urgency_text.ur', self::check((string) $data['urgency_text']['ur'], (string) $data['urgency_text']['en'], null, self::MIN_SCRIPT_RATIO_LINE));
        }

        foreach ((array) ($data['findings'] ?? []) as $i => $f) {
            $code = isset($f['parameter_code']) ? (string) $f['parameter_code'] : null;
            $add("findings[{$i}].finding.ur", self::check((string) $f['finding']['ur'], (string) $f['finding']['en'], $code, self::MIN_SCRIPT_RATIO_LINE));
        }

        foreach (['also_consider', 'could_be_wrong'] as $list) {
            foreach ((array) ($data[$list] ?? []) as $i => $pair) {
                $add("{$list}[{$i}].ur", self::check((string) $pair['ur'], (string) $pair['en'], null, self::MIN_SCRIPT_RATIO_LINE));
            }
        }

        foreach ((array) ($data['interpretations'] ?? []) as $i => $x) {
            $add("interpretations[{$i}].text.ur", self::check((string) $x['text']['ur'], (string) $x['text']['en'], null, self::MIN_SCRIPT_RATIO_LINE));
        }

        return array_slice($problems, 0, 10);
    }
}
