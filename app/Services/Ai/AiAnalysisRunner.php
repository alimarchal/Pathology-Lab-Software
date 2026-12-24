<?php

namespace App\Services\Ai;

use App\Models\Ai\AiAnalysis;
use App\Models\Ai\AiAnalysisFinding;
use App\Models\Ai\AiAnalysisRun;
use App\Models\Catalog\Test;
use App\Services\Ai\Providers\AiRequest;
use App\Support\Ai\AiSchemas;
use App\Support\Ai\AiTexts;
use App\Support\Ai\UrduGuard;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Executes one queued analysis: asks every selected model (a failing model never stops the others), consolidates the answers with the
 * confidence engine, validates follow-up test codes against the company catalogue and stores everything. It only ever writes to the
 * ai_* tables: results, flags and statuses are never touched.
 */
class AiAnalysisRunner
{
    public function __construct(
        private AiSettings $settings, private AiProviderFactory $factory, private StructuredRunner $structured,
        private PromptRepository $prompts, private ConfidenceEngine $engine,
    ) {}

    public function execute(AiAnalysis $analysis): AiAnalysis
    {
        $started = hrtime(true);
        $envelope = (array) $analysis->payload;
        $sent = (array) ($envelope['sent'] ?? []);
        $index = (array) ($envelope['index'] ?? []);
        $ordered = (array) ($envelope['ordered'] ?? []);

        $request = new AiRequest(
            $this->prompts->get($analysis->prompt_version)."\n\n".Specialist::brief($envelope['specialist'] ?? null),
            $this->prompts->userMessage($sent, $ordered),
            AiSchemas::analysis(), 'lab_analysis', (int) config('ai.max_tokens', 4096),
        );

        $ok = [];
        $errors = [];
        $tokensIn = $tokensOut = 0;
        $cost = 0.0;

        foreach ((array) $analysis->providers as $planned) {
            $cfg = $this->settings->providerConfig((string) $planned['provider'], (string) $planned['model']);

            if ($cfg === null || $cfg['key'] === '' && $cfg['driver'] !== 'openai_compatible') {
                $errors[] = $planned['provider'].': no API key available';
                $this->storeRun($analysis, (string) $planned['provider'], (string) $planned['model'], new RunOutcome(false, error: 'No API key available.'), 0.0);

                continue;
            }

            try {
                $outcome = $this->structured->run($this->factory->make($cfg), $request, // a finding that writes the parameter's name instead of its code is still good Urdu: not worth asking (and paying) twice
                    fn (array $d) => array_values(array_filter(UrduGuard::checkAnalysis($d), fn (string $p) => ! str_contains($p, 'missing_term'))));
            } catch (Throwable $e) {
                $outcome = new RunOutcome(false, error: 'Provider error: '.class_basename($e));
            }

            $runCost = AiPricing::estimate((array) ($cfg['pricing'] ?? []), $outcome->tokensIn, $outcome->tokensOut);
            $this->storeRun($analysis, $cfg['name'], $cfg['model'], $outcome, $runCost);
            $tokensIn += $outcome->tokensIn;
            $tokensOut += $outcome->tokensOut;
            $cost += $runCost;

            if ($outcome->ok && $outcome->data !== null) {
                $urduOk = $outcome->semanticProblems === [];
                $ok[] = ['provider' => $cfg['name'], 'model' => $cfg['model'], 'data' => $urduOk ? $outcome->data : $this->stripUrdu($outcome->data), 'urdu_ok' => $urduOk, 'urdu_regenerated' => $outcome->semanticRetried && $urduOk, 'raw' => $outcome->data];
            } else {
                $errors[] = $cfg['name'].': '.($outcome->error ?? 'failed');
            }
        }

        $latency = (int) ((hrtime(true) - $started) / 1_000_000);

        if ($ok === []) {
            $analysis->forceFill([
                'status' => 'failed', 'finished_at' => now(), 'latency_ms' => $latency, 'tokens_in' => $tokensIn, 'tokens_out' => $tokensOut, 'cost_estimate' => $cost,
                'error' => mb_substr('No AI provider returned a usable answer. '.implode(' | ', $errors), 0, 500),
            ])->save();

            return $analysis;
        }

        $consolidated = $this->engine->consolidate($ok, $index);
        $follow = $this->followUp($ok, $consolidated['findings'], $ordered);
        $findings = $consolidated['findings'];
        $urgency = $this->urgency($ok, $findings, $index);
        $urdu = collect($ok)->first(fn ($r) => $r['urdu_ok']);
        $primary = $ok[0]['data'];
        $limits = $this->couldBeWrong($ok, $consolidated, $urdu === null);

        DB::transaction(function () use ($analysis, $consolidated, $findings, $follow, $urgency, $urdu, $primary, $limits, $ok, $latency, $tokensIn, $tokensOut, $cost): void {
            $note = AiTexts::doctorNote($findings, $consolidated['score'], $consolidated['label'], count($ok), $consolidated['models_disagree'], $urgency, array_column($follow['tests'], 'code'));
            $forced = $urgency === 'critical' && ! in_array('critical', array_map(fn ($r) => $r['data']['urgency'], $ok), true);

            foreach ($findings as $f) {
                AiAnalysisFinding::query()->create([
                    'analysis_id' => $analysis->getKey(), 'parameter_id' => $f['parameter_id'], 'parameter_code' => $f['parameter_code'], 'finding_key' => $f['finding_key'],
                    'direction' => $f['direction'], 'cluster' => $f['cluster'], 'finding_text' => $f['finding_en'], 'finding_text_ur' => $urdu !== null && $f['finding_ur'] !== '' ? $f['finding_ur'] : null,
                    'evidence' => $f['evidence'], 'urgency' => $f['urgency'], 'models_agreeing' => $f['models_agreeing'], 'models_total' => $f['models_total'], 'agreement' => $f['agreement'],
                    'rule_check' => $f['rule_check'], 'model_certainty' => $f['model_certainty'], 'confidence' => $f['confidence'], 'confidence_label' => $f['confidence_label'],
                    'confidence_breakdown' => $f['breakdown'], 'models_disagree' => $f['models_disagree'], 'followup_codes' => array_values(array_intersect($f['followup_codes'], array_column($follow['tests'], 'code'))),
                    'sort_order' => $f['sort_order'],
                ]);
            }

            $breakdown = $consolidated['breakdown'] + ['dropped_followup_codes' => $follow['dropped'], 'models' => array_map(fn ($r) => ['provider' => $r['provider'], 'model' => $r['model'], 'urdu_ok' => $r['urdu_ok']], $ok)];

            $analysis->forceFill([
                'status' => 'done', 'finished_at' => now(), 'latency_ms' => $latency, 'tokens_in' => $tokensIn, 'tokens_out' => $tokensOut, 'cost_estimate' => $cost,
                'summary_en' => $primary['summary_en'], 'summary_ur' => $urdu['data']['summary_ur'] ?? null,
                'urdu_status' => $urdu === null ? 'hidden' : ($urdu['urdu_regenerated'] ? 'regenerated' : 'ok'),
                'doctor_note_en' => $note['en'], 'doctor_note_ur' => $note['ur'],
                'urgency' => $urgency,
                'urgency_text' => $forced ? AiTexts::criticalLab() : ($urdu !== null ? ($urdu['data']['urgency_text'] ?? null) : (isset($primary['urgency_text']) ? ['en' => $primary['urgency_text']['en'], 'ur' => null] : null)),
                'interpretations' => $this->interpretations($ok[0]['data'], $urdu !== null),
                'also_consider' => $this->mergePairs($ok, 'also_consider', $urdu !== null, 10),
                'could_be_wrong' => $limits,
                'followup_tests' => $follow['tests'],
                'confidence_score' => $consolidated['score'], 'confidence_label' => $consolidated['label'], 'confidence_breakdown' => $breakdown, 'models_disagree' => $consolidated['models_disagree'],
                'error' => null,
            ])->save();
        });

        return $analysis;
    }

    private function storeRun(AiAnalysis $analysis, string $provider, string $model, RunOutcome $o, float $cost): void
    {
        AiAnalysisRun::query()->create([
            'analysis_id' => $analysis->getKey(), 'provider' => $provider, 'model' => $model, 'purpose' => 'analysis',
            'raw_output' => $o->raw !== '' ? $o->raw : null, 'parsed_ok' => $o->ok, 'repaired' => $o->repaired, 'refused' => $o->refused, 'attempts' => max(1, $o->attempts),
            'tokens_in' => $o->tokensIn, 'tokens_out' => $o->tokensOut, 'latency_ms' => $o->latencyMs, 'cost_estimate' => $cost, 'error' => $o->error !== null ? mb_substr($o->error, 0, 500) : null,
        ]);
    }

    /** @param  array<string, mixed>  $d */
    private function stripUrdu(array $d): array
    {
        $d['summary_ur'] = '';
        isset($d['urgency_text']) && $d['urgency_text']['ur'] = '';

        foreach ((array) ($d['findings'] ?? []) as $i => $f) {
            $d['findings'][$i]['finding']['ur'] = '';
        }

        foreach (['also_consider', 'could_be_wrong'] as $k) {
            foreach ((array) ($d[$k] ?? []) as $i => $_) {
                $d[$k][$i]['ur'] = '';
            }
        }

        foreach ((array) ($d['interpretations'] ?? []) as $i => $_) {
            $d['interpretations'][$i]['text']['ur'] = '';
        }

        foreach ((array) ($d['follow_up'] ?? []) as $i => $_) {
            isset($d['follow_up'][$i]['reason']) && $d['follow_up'][$i]['reason']['ur'] = '';
        }

        return $d;
    }

    /** @return array{tests: list<array<string, string>>, dropped: int} */
    private function followUp(array $ok, array $findings, array $ordered): array
    {
        $reasons = [];

        foreach ($ok as $r) {
            foreach ((array) ($r['data']['follow_up'] ?? []) as $f) {
                $c = strtoupper(trim((string) $f['code']));
                $reasons[$c] ??= ['en' => (string) ($f['reason']['en'] ?? ''), 'ur' => (string) ($f['reason']['ur'] ?? '')];
            }
        }

        foreach ($findings as $f) {
            foreach ($f['followup_codes'] as $c) {
                $reasons[$c] ??= ['en' => '', 'ur' => ''];
            }
        }

        $reasons = array_filter($reasons, fn ($v, $k) => $k !== '' && ! in_array($k, $ordered, true), ARRAY_FILTER_USE_BOTH);
        $known = $reasons === [] ? collect() : Test::query()->where('is_active', true)->whereNull('deleted_at')->whereIn(DB::raw('upper(code)'), array_keys($reasons))->get(['code', 'name'])->keyBy(fn ($t) => strtoupper($t->code));
        $tests = [];

        foreach ($reasons as $code => $reason) {
            if ($known->has($code)) {
                $tests[] = ['code' => $known[$code]->code, 'name' => $known[$code]->name, 'reason_en' => $reason['en'], 'reason_ur' => $reason['ur']];
            }
        }

        return ['tests' => $tests, 'dropped' => count($reasons) - count($tests)];
    }

    /** @param  list<array<string, mixed>>  $findings */
    private function urgency(array $ok, array $findings, array $index): string
    {
        $all = array_merge(array_column(array_column($ok, 'data'), 'urgency'), array_column($findings, 'urgency'));

        if (collect($index)->contains(fn ($i) => $i['is_critical'])) {
            $all[] = 'critical';
        }

        return $this->engine->maxUrgency($all);
    }

    /** @return list<array{rank: int, text_en: string, text_ur: ?string, codes: list<string>}> */
    private function interpretations(array $data, bool $withUrdu): array
    {
        $out = [];

        foreach ((array) ($data['interpretations'] ?? []) as $i => $x) {
            $out[] = ['rank' => (int) ($x['rank'] ?? $i + 1), 'text_en' => (string) $x['text']['en'], 'text_ur' => $withUrdu && ($x['text']['ur'] ?? '') !== '' ? (string) $x['text']['ur'] : null, 'codes' => array_map('strval', (array) ($x['supporting_parameter_codes'] ?? []))];
        }

        usort($out, fn ($a, $b) => $a['rank'] <=> $b['rank']);

        return array_slice($out, 0, 8);
    }

    /** @return list<array{en: string, ur: ?string}> union across models, de-duplicated by English text */
    private function mergePairs(array $ok, string $key, bool $withUrdu, int $max): array
    {
        $seen = [];

        foreach ($ok as $r) {
            foreach ((array) ($r['data'][$key] ?? []) as $p) {
                $k = mb_strtolower(trim((string) $p['en']));
                $k !== '' && ! isset($seen[$k]) && $seen[$k] = ['en' => (string) $p['en'], 'ur' => $withUrdu && ($p['ur'] ?? '') !== '' ? (string) $p['ur'] : null];
            }
        }

        return array_slice(array_values($seen), 0, $max);
    }

    /** @return list<array{en: string, ur: ?string}> the models' own caveats plus the engine's honest-doubt notes */
    private function couldBeWrong(array $ok, array $c, bool $urduHidden): array
    {
        $list = $this->mergePairs($ok, 'could_be_wrong', ! $urduHidden, 8);
        $extra = [];
        $b = $c['breakdown'];

        $c['models_disagree'] && $extra = array_merge($extra, AiTexts::limitation('models_disagree'));
        $c['label'] === 'low' && $extra = array_merge($extra, AiTexts::limitation('low_confidence'));
        $b['rule_disagreements'] > 0 && $extra = array_merge($extra, AiTexts::limitation('rule_disagreement'));
        $b['missed_flags'] !== [] && $extra = array_merge($extra, AiTexts::limitation('missed_flags', ['n' => count($b['missed_flags'])]));
        $b['single_model'] && $extra = array_merge($extra, AiTexts::limitation('single_model'));
        $urduHidden && $extra = array_merge($extra, AiTexts::limitation('urdu_hidden'));

        foreach ($extra as $e) {
            $list[] = ['en' => $e['en'], 'ur' => $urduHidden ? null : $e['ur']];
        }

        return $list;
    }
}
