<?php

namespace App\Services\Ai;

/**
 * Computed confidence (addendum 17): a single model's self-reported confidence is unreliable, so the score is built from three parts,
 * each stored with the result:
 *   agreement (0.45)  share of the successful models that report the same finding (parameter + direction), with a small bonus when they
 *                     also agree on the interpretation cluster. One model alone cannot establish agreement: neutral 0.5 and the score is capped at 0.79.
 *   rules     (0.40)  deterministic cross-check against the lab's flags/patterns: 1.0 flag + pattern, 0.8 flag only, 0.5 not checkable, 0.0 contradiction.
 *   stated    (0.15)  the model's own certainty, shrunk toward 0.5 (deviation halved) because self-reported certainty is poorly calibrated.
 * A contradiction with the lab's own flag (or a parameter/value the model invented) caps the finding at 0.49 (Low): it always downgrades.
 * Labels: High >= 0.80, Medium 0.50-0.79, Low < 0.50. "models disagree" is raised whenever a finding is not reported by every model.
 */
class ConfidenceEngine
{
    public const W_AGREEMENT = 0.45;

    public const W_RULES = 0.40;

    public const W_STATED = 0.15;

    public function __construct(private DeterministicRules $rules) {}

    public static function label(float $score): string
    {
        return $score >= 0.8 ? 'high' : ($score >= 0.5 ? 'medium' : 'low');
    }

    /**
     * @param  list<array{provider: string, model: string, data: array<string, mixed>}>  $runs  successful, schema-valid runs in priority order
     * @param  array<string, array<string, mixed>>  $index
     * @return array{findings: list<array<string, mixed>>, score: float, label: string, models_disagree: bool, breakdown: array<string, mixed>}
     */
    public function consolidate(array $runs, array $index): array
    {
        $eval = $this->rules->evaluate($index);
        $total = count($runs);
        $single = $total < 2;

        // group findings per model first, de-duplicating within a model
        $groups = [];
        $byRef = [];

        foreach ($runs as $i => $run) {
            foreach ((array) ($run['data']['findings'] ?? []) as $f) {
                $ref = $this->rules->resolveRef($f['parameter_code'] ?? null, $index);
                $f['_ref'] = $ref;
                $f['_raw_ref'] = isset($f['parameter_code']) ? strtoupper(trim((string) $f['parameter_code'])) : null;
                $id = $ref ?? ($f['_raw_ref'] !== null && $f['_raw_ref'] !== '' ? $f['_raw_ref'] : null);
                $key = $id !== null ? $id.'|'.DeterministicRules::group((string) $f['direction']) : '-|'.($f['cluster'] ?? 'other');
                $groups[$key]['by_model'][$i] ??= $f;
                $groups[$key]['ref'] = $ref;
                $byRef[$ref ?? ''][$key] = true;
            }
        }

        $out = [];

        foreach ($groups as $key => $g) {
            $members = $g['by_model'];
            $first = reset($members);
            $n = count($members);
            $clusters = array_count_values(array_map(fn ($m) => (string) ($m['cluster'] ?? 'other'), $members));
            arsort($clusters);
            $topCluster = (string) array_key_first($clusters);
            $clusterMatch = max($clusters) / $n;
            $presence = $total > 0 ? $n / $total : 0;
            $agreement = $single ? 0.5 : $presence * (0.75 + 0.25 * $clusterMatch);

            $check = $this->rules->check(['parameter_code' => $first['parameter_code'] ?? null, 'direction' => $first['direction'], 'value' => $first['value'] ?? null, 'cluster' => $topCluster], $index, $eval);
            // when a later model contradicts the lab but the first does not, the worst verdict counts
            foreach ($members as $m) {
                $c = $this->rules->check(['parameter_code' => $m['parameter_code'] ?? null, 'direction' => $m['direction'], 'value' => $m['value'] ?? null, 'cluster' => $m['cluster'] ?? 'other'], $index, $eval);
                $c['verdict'] === 'disagrees' && $check = $c;
            }

            $mean = array_sum(array_map(fn ($m) => (float) $m['certainty'], $members)) / $n;
            $stated = 0.5 + ($mean - 0.5) * 0.5;
            $conf = self::W_AGREEMENT * $agreement + self::W_RULES * $check['score'] + self::W_STATED * $stated;
            $caps = [];

            if ($check['verdict'] === 'disagrees') {
                $conf = min($conf, 0.49);
                $caps[] = 'contradicts_lab_data';
            }

            if ($single) {
                $conf = min($conf, 0.79);
                $caps[] = 'single_model';
            }

            $conf = round(max(0.0, min(1.0, $conf)), 3);
            $conflict = $g['ref'] !== null && count($byRef[$g['ref']] ?? []) > 1;
            $disagree = ! $single && ($n < $total || $conflict);
            $ref = $g['ref'];
            $urg = $this->maxUrgency(array_column($members, 'urgency'));

            // lab critical value: the lab flag decides urgency, never a model
            if ($ref !== null && ($index[$ref]['is_critical'] ?? false)) {
                $urg = 'critical';
            }

            $out[] = [
                'ref' => $ref, 'parameter_id' => $ref !== null ? $index[$ref]['parameter_id'] : null,
                'parameter_code' => $ref !== null ? $index[$ref]['base_code'] : (($first['_raw_ref'] ?? null) ? mb_substr((string) $first['_raw_ref'], 0, 30) : null),
                'finding_key' => mb_substr((string) $key, 0, 160),
                'direction' => (string) $first['direction'], 'cluster' => $topCluster,
                'finding_en' => (string) ($first['finding']['en'] ?? ''),
                'finding_ur' => (string) (collect($members)->map(fn ($m) => (string) ($m['finding']['ur'] ?? ''))->first(fn ($u) => $u !== '') ?? ''),
                'evidence' => $first['evidence'] ?? null, 'value' => $first['value'] ?? null,
                'urgency' => $urg, 'models_agreeing' => $n, 'models_total' => $total, 'agreement' => round($agreement, 3),
                'rule_check' => $check['verdict'], 'model_certainty' => round($mean, 3), 'confidence' => $conf, 'confidence_label' => self::label($conf),
                'models_disagree' => $disagree,
                'followup_codes' => array_values(array_unique(array_map(fn ($c) => strtoupper(trim((string) $c)), array_merge(...array_map(fn ($m) => (array) ($m['followup_test_codes'] ?? []), $members))))),
                'breakdown' => [
                    'agreement' => ['value' => round($agreement, 3), 'weight' => self::W_AGREEMENT, 'models_agreeing' => $n, 'models_total' => $total, 'cluster_match' => round($clusterMatch, 3), 'neutral_single_model' => $single],
                    'rules' => ['value' => $check['score'], 'weight' => self::W_RULES, 'verdict' => $check['verdict'], 'reasons' => $check['reasons']],
                    'stated' => ['value' => round($stated, 3), 'weight' => self::W_STATED, 'mean_certainty' => round($mean, 3), 'note' => 'down-weighted: deviation from 0.5 halved'],
                    'caps' => $caps, 'conflicting_directions' => $conflict,
                ],
            ];
        }

        $rank = ['routine' => 0, 'soon' => 1, 'urgent' => 2, 'critical' => 3];
        usort($out, fn ($a, $b) => [$rank[$b['urgency']], $b['confidence']] <=> [$rank[$a['urgency']], $a['confidence']]);

        foreach ($out as $i => &$f) {
            $f['sort_order'] = $i;
        }
        unset($f);

        [$score, $summary] = $this->aggregate($out, $index, $eval, $total, $single);

        return ['findings' => $out, 'score' => $score, 'label' => self::label($score), 'models_disagree' => $summary['models_disagree'], 'breakdown' => $summary];
    }

    /**
     * @param  list<array<string, mixed>>  $findings
     * @return array{0: float, 1: array<string, mixed>}
     */
    private function aggregate(array $findings, array $index, array $eval, int $total, bool $single): array
    {
        $covered = array_filter(array_column($findings, 'ref'));
        $missed = [];
        $penalty = 0.0;

        foreach ($this->rules->abnormalFlags($index) as $ref => $flag) {
            if (! in_array($ref, $covered, true)) {
                $missed[] = ['code' => $index[$ref]['base_code'], 'ref' => $ref, 'flag' => $flag];
                $penalty += str_starts_with($flag, 'critical') ? 0.15 : 0.03;
            }
        }

        $disagreements = count(array_filter($findings, fn ($f) => $f['rule_check'] === 'disagrees'));
        $modelsDisagree = (bool) array_filter($findings, fn ($f) => $f['models_disagree']);

        if ($findings === []) {
            $labAbnormal = count($this->rules->abnormalFlags($index));
            $agreement = $single ? 0.5 : 1.0;
            $rule = $labAbnormal === 0 ? 1.0 : 0.0;
            $score = self::W_AGREEMENT * $agreement + self::W_RULES * $rule + self::W_STATED * 0.5;
            $parts = ['agreement' => $agreement, 'rules' => $rule, 'stated' => 0.5, 'note' => 'no abnormal findings reported'];
        } else {
            $weights = array_map(fn ($f) => match ($f['urgency']) {
                'critical' => 2.0, 'urgent' => 1.5, default => 1.0
            }, $findings);
            $score = 0.0;

            foreach ($findings as $i => $f) {
                $score += $weights[$i] * $f['confidence'];
            }

            $score /= array_sum($weights);
            $parts = [
                'agreement' => round(array_sum(array_column($findings, 'agreement')) / count($findings), 3),
                'rules' => round(array_sum(array_map(fn ($f) => $f['breakdown']['rules']['value'], $findings)) / count($findings), 3),
                'stated' => round(array_sum(array_column($findings, 'model_certainty')) / count($findings), 3),
                'note' => 'urgency-weighted mean of the finding confidences',
            ];
        }

        $caps = [];
        $score -= min($penalty, 0.3);
        $penalty > 0 && $caps[] = 'lab_flags_not_mentioned';

        if ($disagreements > 0 || ($findings === [] && $this->rules->abnormalFlags($index) !== [])) {
            $score = min($score, 0.49);
            $caps[] = 'contradicts_lab_data';
        }

        if ($single) {
            $score = min($score, 0.79);
            $caps[] = 'single_model';
        }

        $score = round(max(0.0, min(1.0, $score)), 3);

        return [$score, [
            'formula' => 'weighted: agreement 0.45 + rules 0.40 + stated 0.15 (stated certainty down-weighted); thresholds High>=0.8, Medium>=0.5',
            'weights' => ['agreement' => self::W_AGREEMENT, 'rules' => self::W_RULES, 'stated' => self::W_STATED],
            'components' => $parts, 'models_ok' => $total, 'single_model' => $single, 'models_disagree' => $modelsDisagree,
            'rule_disagreements' => $disagreements, 'missed_flags' => $missed, 'caps' => $caps,
            'patterns_fired' => array_map(fn ($p) => ['cluster' => $p['cluster'], 'label' => $p['label']], $eval['patterns']),
        ]];
    }

    /** @param  list<?string>  $urgencies */
    public function maxUrgency(array $urgencies): string
    {
        $rank = ['routine' => 0, 'soon' => 1, 'urgent' => 2, 'critical' => 3];
        $best = 'routine';

        foreach ($urgencies as $u) {
            if (isset($rank[(string) $u]) && $rank[$u] > $rank[$best]) {
                $best = $u;
            }
        }

        return $best;
    }
}
