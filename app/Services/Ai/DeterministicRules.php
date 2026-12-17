<?php

namespace App\Services\Ai;

/**
 * Deterministic cross-check of what a model says against facts the lab already holds: the lab's own flags, critical flags, delta flags and a
 * few simple textbook patterns. The patterns use the lab's FLAGS (so age/sex-specific ranges are respected), except HbA1c bands which are
 * fixed clinical cut-offs. This is a sanity check on the model, never a diagnosis.
 */
class DeterministicRules
{
    /** canonical analyte => normalised code / name keywords */
    private const ALIASES = [
        'HB' => ['HB', 'HGB', 'HAEMOGLOBIN', 'HEMOGLOBIN'], 'MCV' => ['MCV'], 'MCH' => ['MCH'], 'MCHC' => ['MCHC'], 'WBC' => ['WBC', 'TLC', 'TWBC'],
        'NEUT' => ['NEUT', 'NEU', 'NEUTROPHILS', 'NEUTROPHIL'], 'ALT' => ['ALT', 'SGPT', 'ALAT'], 'AST' => ['AST', 'SGOT', 'ASAT'], 'ALP' => ['ALP', 'ALKPHOS'], 'GGT' => ['GGT'],
        'CREAT' => ['CREAT', 'CREATININE', 'CRE', 'SCR', 'SCREAT'], 'UREA' => ['UREA', 'BUN'], 'HBA1C' => ['HBA1C', 'A1C', 'HBA1', 'GLYCATEDHAEMOGLOBIN', 'GLYCATEDHEMOGLOBIN'],
        'GLU' => ['GLU', 'GLUCOSE', 'FBS', 'RBS', 'FBG', 'FPG'], 'LDL' => ['LDL', 'LDLC'], 'TC' => ['TC', 'CHOL', 'CHOLESTEROL', 'TCHOL'], 'TG' => ['TG', 'TRIG', 'TRIGLYCERIDES'],
        'TSH' => ['TSH'], 'NA' => ['NA', 'SODIUM'], 'K' => ['K', 'POTASSIUM'],
    ];

    /**
     * @param  array<string, array<string, mixed>>  $index  payload index (ref => info)
     * @return array{directions: array<string, ?string>, patterns: list<array<string, mixed>>, canonical: array<string, string>}
     */
    public function evaluate(array $index): array
    {
        $canonical = [];
        $dir = [];

        foreach ($index as $ref => $info) {
            $c = $this->canonical((string) $info['base_code'], (string) ($info['name'] ?? ''));
            $c !== null && ! isset($canonical[$c]) && $canonical[$c] = $ref;
            $dir[$ref] = $this->effectiveDirection($info, $c);
        }

        $d = fn (string $a) => isset($canonical[$a]) ? ($dir[$canonical[$a]] ?? null) : null;
        $refs = fn (string ...$a) => array_values(array_filter(array_map(fn ($x) => $canonical[$x] ?? null, $a)));
        $low = fn (string $a) => $d($a) === 'low';
        $high = fn (string $a) => $d($a) === 'high';
        $patterns = [];

        if ($low('HB') && $low('MCV') && ($low('MCH') || $low('MCHC'))) {
            $patterns[] = ['cluster' => 'microcytic_anaemia', 'direction' => 'low', 'refs' => $refs('HB', 'MCV', 'MCH', 'MCHC'), 'label' => 'Low Hb with low MCV and low MCH/MCHC (microcytic hypochromic indices)'];
        } elseif ($low('HB') && $high('MCV')) {
            $patterns[] = ['cluster' => 'macrocytic_anaemia', 'direction' => 'low', 'refs' => $refs('HB', 'MCV'), 'label' => 'Low Hb with high MCV'];
        } elseif ($low('HB') && $d('MCV') === 'normal') {
            $patterns[] = ['cluster' => 'normocytic_anaemia', 'direction' => 'low', 'refs' => $refs('HB', 'MCV'), 'label' => 'Low Hb with normal MCV'];
        }

        if ($high('ALT') || $high('AST')) {
            $patterns[] = ['cluster' => 'liver_injury', 'direction' => 'high', 'refs' => $refs('ALT', 'AST'), 'label' => 'Raised ALT/AST (transaminase pattern)'];
        }

        if ($high('ALP') && ($high('GGT') || $d('GGT') === null)) {
            $patterns[] = ['cluster' => 'cholestasis', 'direction' => 'high', 'refs' => $refs('ALP', 'GGT'), 'label' => 'Raised ALP (with GGT when available)'];
        }

        if ($high('CREAT') || ($high('UREA') && $d('CREAT') !== 'normal')) {
            $patterns[] = ['cluster' => 'renal_impairment', 'direction' => 'high', 'refs' => $refs('CREAT', 'UREA'), 'label' => 'Raised creatinine and/or urea'];
        }

        if ($high('HBA1C') || $high('GLU')) {
            $patterns[] = ['cluster' => 'dysglycaemia', 'direction' => 'high', 'refs' => $refs('HBA1C', 'GLU'), 'label' => 'Raised HbA1c / glucose'];
        }

        if ($high('LDL') || $high('TC') || $high('TG')) {
            $patterns[] = ['cluster' => 'dyslipidaemia', 'direction' => 'high', 'refs' => $refs('LDL', 'TC', 'TG'), 'label' => 'Raised LDL / cholesterol / triglycerides'];
        }

        if ($high('WBC')) {
            $patterns[] = ['cluster' => 'infection_inflammation', 'direction' => 'high', 'refs' => $refs('WBC', 'NEUT'), 'label' => 'Raised WBC (with neutrophils when available)'];
        }

        if (in_array($d('TSH'), ['low', 'high'], true)) {
            $patterns[] = ['cluster' => 'thyroid_dysfunction', 'direction' => $d('TSH'), 'refs' => $refs('TSH'), 'label' => 'Abnormal TSH'];
        }

        if (in_array($d('NA'), ['low', 'high'], true) || in_array($d('K'), ['low', 'high'], true)) {
            $patterns[] = ['cluster' => 'electrolyte_disturbance', 'direction' => 'abnormal', 'refs' => $refs('NA', 'K'), 'label' => 'Abnormal sodium/potassium'];
        }

        return ['directions' => $dir, 'patterns' => $patterns, 'canonical' => $canonical];
    }

    /**
     * Verdict on one model finding.
     *
     * @param  array<string, mixed>  $finding  parameter_code, direction, value, cluster
     * @param  array<string, array<string, mixed>>  $index
     * @param  array<string, mixed>  $eval  result of evaluate()
     * @return array{verdict: string, score: float, reasons: list<string>, ref: ?string}
     */
    public function check(array $finding, array $index, array $eval): array
    {
        $ref = $this->resolveRef($finding['parameter_code'] ?? null, $index);
        $cluster = (string) ($finding['cluster'] ?? 'other');
        $fd = self::group((string) ($finding['direction'] ?? 'abnormal'));

        if ($ref === null) {
            if (! empty($finding['parameter_code'])) {
                return ['verdict' => 'disagrees', 'score' => 0.0, 'reasons' => ['The model cited a parameter that is not in this order\'s results.'], 'ref' => null];
            }

            $fired = array_filter($eval['patterns'], fn ($p) => $p['cluster'] === $cluster);

            return $fired !== []
                ? ['verdict' => 'agrees', 'score' => 0.9, 'reasons' => ['Supported by rule: '.reset($fired)['label']], 'ref' => null]
                : ['verdict' => 'neutral', 'score' => 0.5, 'reasons' => ['No deterministic rule covers this interpretation.'], 'ref' => null];
        }

        $info = $index[$ref];
        $reasons = [];
        $given = $finding['value'] ?? null;

        if ($given !== null && is_numeric($given) && is_numeric($info['value_numeric'])) {
            $a = (float) $given;
            $b = (float) $info['value_numeric'];

            if (abs($a - $b) > max(abs($b) * 0.01, 0.0005)) {
                return ['verdict' => 'disagrees', 'score' => 0.0, 'reasons' => ["Value quoted by the model ({$given}) differs from the lab value ({$info['value_numeric']})."], 'ref' => $ref];
            }
        }

        $lab = $eval['directions'][$ref] ?? null;
        $raw = (string) ($finding['direction'] ?? '');

        if (str_starts_with($raw, 'critical_') && ! $info['is_critical'] && $lab !== null) {
            return ['verdict' => 'disagrees', 'score' => 0.0, 'reasons' => ['The model calls the value critical but the lab flag is not critical.'], 'ref' => $ref];
        }

        if ($lab === null) {
            return ['verdict' => 'neutral', 'score' => 0.5, 'reasons' => ['The lab holds no range or flag for this parameter.'], 'ref' => $ref];
        }

        $agrees = match (true) {
            $fd === 'normal' => $lab === 'normal',
            $lab === 'normal' => false,
            $lab === 'abnormal', $fd === 'abnormal' => true,
            default => $fd === $lab,
        };

        if (! $agrees) {
            return ['verdict' => 'disagrees', 'score' => 0.0, 'reasons' => ["Model says {$raw} but the lab flag is ".($info['flag'] ?? $lab).'.'], 'ref' => $ref];
        }

        $supported = array_filter($eval['patterns'], fn ($p) => $p['cluster'] === $cluster && in_array($ref, $p['refs'], true));

        if ($supported !== []) {
            $reasons[] = 'Lab flag agrees and rule pattern supports it: '.reset($supported)['label'];

            return ['verdict' => 'agrees', 'score' => 1.0, 'reasons' => $reasons, 'ref' => $ref];
        }

        return ['verdict' => 'agrees', 'score' => 0.8, 'reasons' => ['Consistent with the lab flag ('.($info['flag'] ?? $lab).').'], 'ref' => $ref];
    }

    /** Lab-flagged parameters (abnormal) and whether a critical one: [ref => flag] */
    public function abnormalFlags(array $index): array
    {
        $out = [];

        foreach ($index as $ref => $info) {
            if (! empty($info['flag']) && $info['flag'] !== 'normal') {
                $out[$ref] = $info['flag'];
            }
        }

        return $out;
    }

    public static function group(string $direction): string
    {
        return match ($direction) {
            'low', 'critical_low' => 'low', 'high', 'critical_high' => 'high', default => $direction,
        };
    }

    /** @param  array<string, array<string, mixed>>  $index */
    public function resolveRef(?string $code, array $index): ?string
    {
        if ($code === null || trim($code) === '') {
            return null;
        }

        $code = strtoupper(trim($code));

        if (isset($index[$code])) {
            return $code;
        }

        $matches = array_keys(array_filter($index, fn ($i) => $i['base_code'] === $code));

        return count($matches) === 1 ? $matches[0] : null;
    }

    /** @param  array<string, mixed>  $info */
    private function effectiveDirection(array $info, ?string $canonical): ?string
    {
        if ($canonical === 'HBA1C' && is_numeric($info['value_numeric']) && (float) $info['value_numeric'] < 20) {
            return (float) $info['value_numeric'] >= 5.7 ? 'high' : 'normal'; // % scale; 5.7-6.4 pre-diabetes range, >= 6.5 diabetes range
        }

        return match ($info['flag'] ?? null) {
            'low', 'critical_low' => 'low', 'high', 'critical_high' => 'high', 'abnormal' => 'abnormal', 'normal' => 'normal', default => null,
        };
    }

    private function canonical(string $code, string $name): ?string
    {
        $norm = fn (string $s) => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $s) ?? '');
        $c = $norm($code);
        $n = $norm($name);

        foreach (self::ALIASES as $canonical => $aliases) {
            if (in_array($c, $aliases, true)) {
                return $canonical;
            }
        }

        foreach (self::ALIASES as $canonical => $aliases) {
            foreach ($aliases as $alias) {
                if (strlen($alias) >= 6 && $n === $alias) {
                    return $canonical;
                }
            }
        }

        return null;
    }
}
