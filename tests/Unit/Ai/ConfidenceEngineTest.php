<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\ConfidenceEngine;
use App\Services\Ai\DeterministicRules;
use PHPUnit\Framework\TestCase;

class ConfidenceEngineTest extends TestCase
{
    private ConfidenceEngine $engine;

    protected function setUp(): void
    {
        $this->engine = new ConfidenceEngine(new DeterministicRules);
    }

    /** @return array<string, array<string, mixed>> */
    private function index(array $over = []): array
    {
        $row = fn (string $code, string $value, ?string $flag, bool $critical = false) => ['parameter_id' => 'p-'.$code, 'base_code' => $code, 'name' => $code, 'test_code' => 'T', 'flag' => $flag, 'value_numeric' => $value, 'value_text' => null, 'unit' => null, 'delta_flag' => false, 'is_critical' => $critical];

        return array_replace([
            'HB' => $row('HB', '7.9', 'low'), 'MCV' => $row('MCV', '68', 'low'), 'MCH' => $row('MCH', '22', 'low'), 'GLU' => $row('GLU', '92', 'normal'),
        ], $over);
    }

    private function finding(string $code, string $dir, string $cluster = 'microcytic_anaemia', float $certainty = 0.9, ?string $value = null, string $urgency = 'routine'): array
    {
        return ['parameter_code' => $code, 'direction' => $dir, 'value' => $value, 'finding' => ['en' => "{$code} {$dir}", 'ur' => "{$code} ہے"], 'evidence' => $code, 'cluster' => $cluster, 'urgency' => $urgency, 'certainty' => $certainty, 'followup_test_codes' => []];
    }

    private function runOf(string $name, array $findings): array
    {
        return ['provider' => $name, 'model' => 'm', 'data' => ['findings' => $findings, 'urgency' => 'routine']];
    }

    public function test_two_models_agreeing_with_flags_and_pattern_is_high(): void
    {
        $f = [$this->finding('HB', 'low', value: '7.9'), $this->finding('MCV', 'low', value: '68')];
        $r = $this->engine->consolidate([$this->runOf('a', $f), $this->runOf('b', $f)], $this->index());

        $hb = collect($r['findings'])->firstWhere('parameter_code', 'HB');
        $this->assertSame('high', $hb['confidence_label']);
        $this->assertGreaterThanOrEqual(0.8, $hb['confidence']);
        $this->assertSame(1.0, $hb['agreement']);
        $this->assertSame('agrees', $hb['rule_check']);
        $this->assertFalse($hb['models_disagree']);
        $this->assertSame(1.0, $hb['breakdown']['rules']['value']);
        $this->assertSame('high', $r['label']);
        $this->assertFalse($r['models_disagree']);
        // 0.45*1 + 0.40*1 + 0.15*(0.5+0.4*0.5)=0.45+0.40+0.105
        $this->assertEqualsWithDelta(0.955, $hb['confidence'], 0.001);
    }

    public function test_a_finding_only_one_of_two_models_reports_is_medium_or_lower_and_flags_disagreement(): void
    {
        $r = $this->engine->consolidate([
            $this->runOf('a', [$this->finding('HB', 'low'), $this->finding('MCV', 'low')]),
            $this->runOf('b', [$this->finding('HB', 'low')]),
        ], $this->index());

        $mcv = collect($r['findings'])->firstWhere('parameter_code', 'MCV');
        $this->assertTrue($mcv['models_disagree']);
        $this->assertSame(0.5, $mcv['agreement']);
        $this->assertSame('medium', $mcv['confidence_label']);
        $this->assertTrue($r['models_disagree']);
        $this->assertLessThan(0.955, $mcv['confidence']);
    }

    public function test_contradicting_the_lab_flag_always_downgrades_to_low_even_when_models_agree(): void
    {
        // lab says glucose is normal; both models claim it is high
        $f = [$this->finding('GLU', 'high', 'dysglycaemia', 0.99, '92')];
        $r = $this->engine->consolidate([$this->runOf('a', $f), $this->runOf('b', $f)], $this->index());
        $glu = $r['findings'][0];

        $this->assertSame('disagrees', $glu['rule_check']);
        $this->assertSame('low', $glu['confidence_label']);
        $this->assertLessThanOrEqual(0.49, $glu['confidence']);
        $this->assertContains('contradicts_lab_data', $glu['breakdown']['caps']);
        $this->assertSame('low', $r['label']);
        $this->assertSame(1, $r['breakdown']['rule_disagreements']);
    }

    public function test_opposite_direction_invented_parameter_and_misquoted_value_are_contradictions(): void
    {
        $idx = $this->index();
        $opposite = $this->engine->consolidate([$this->runOf('a', [$this->finding('HB', 'high')]), $this->runOf('b', [$this->finding('HB', 'high')])], $idx)['findings'][0];
        $this->assertSame('disagrees', $opposite['rule_check']);

        $invented = $this->engine->consolidate([$this->runOf('a', [$this->finding('FERR', 'low', 'other')]), $this->runOf('b', [$this->finding('FERR', 'low', 'other')])], $idx)['findings'][0];
        $this->assertSame('disagrees', $invented['rule_check']);
        $this->assertNull($invented['parameter_id']);
        $this->assertSame('low', $invented['confidence_label']);

        $misquoted = $this->engine->consolidate([$this->runOf('a', [$this->finding('HB', 'low', value: '12.9')]), $this->runOf('b', [$this->finding('HB', 'low', value: '12.9')])], $idx)['findings'][0];
        $this->assertSame('disagrees', $misquoted['rule_check']);
        $this->assertStringContainsString('differs from the lab value', $misquoted['breakdown']['rules']['reasons'][0]);
    }

    public function test_a_model_cannot_call_a_value_critical_when_the_lab_did_not(): void
    {
        $r = $this->engine->consolidate([$this->runOf('a', [$this->finding('HB', 'critical_low')]), $this->runOf('b', [$this->finding('HB', 'critical_low')])], $this->index());
        $this->assertSame('disagrees', $r['findings'][0]['rule_check']);
    }

    public function test_one_model_alone_is_capped_at_medium_and_agreement_is_neutral(): void
    {
        $r = $this->engine->consolidate([$this->runOf('a', [$this->finding('HB', 'low', certainty: 1.0), $this->finding('MCV', 'low', certainty: 1.0)])], $this->index());
        $hb = $r['findings'][0];

        $this->assertSame(0.5, $hb['agreement']);
        $this->assertTrue($r['breakdown']['single_model']);
        $this->assertLessThan(0.8, $hb['confidence']);
        $this->assertNotSame('high', $r['label']);
        $this->assertFalse($hb['models_disagree'], 'one model cannot disagree with itself');
    }

    public function test_stated_certainty_is_down_weighted(): void
    {
        $lo = $this->engine->consolidate([$this->runOf('a', [$this->finding('HB', 'low', certainty: 0.0)]), $this->runOf('b', [$this->finding('HB', 'low', certainty: 0.0)])], $this->index())['findings'][0];
        $hi = $this->engine->consolidate([$this->runOf('a', [$this->finding('HB', 'low', certainty: 1.0)]), $this->runOf('b', [$this->finding('HB', 'low', certainty: 1.0)])], $this->index())['findings'][0];

        // the whole range of self-reported certainty moves the score by at most 0.15 * 0.5 = 0.075
        $this->assertEqualsWithDelta(0.075, $hi['confidence'] - $lo['confidence'], 0.002);
    }

    public function test_conflicting_directions_between_models_raise_the_disagree_marker(): void
    {
        $r = $this->engine->consolidate([$this->runOf('a', [$this->finding('HB', 'low')]), $this->runOf('b', [$this->finding('HB', 'high')])], $this->index());

        $this->assertCount(2, $r['findings']);
        $this->assertTrue($r['models_disagree']);
        $this->assertTrue(collect($r['findings'])->every(fn ($f) => $f['models_disagree'] && $f['breakdown']['conflicting_directions']));
    }

    public function test_lab_flags_the_models_did_not_mention_are_listed_and_critical_ones_cost_more(): void
    {
        $idx = $this->index(['K' => ['parameter_id' => 'p-k', 'base_code' => 'K', 'name' => 'Potassium', 'test_code' => 'T', 'flag' => 'critical_high', 'value_numeric' => '7.1', 'value_text' => null, 'unit' => null, 'delta_flag' => false, 'is_critical' => true]]);
        $f = [$this->finding('HB', 'low'), $this->finding('MCV', 'low')];
        $with = $this->engine->consolidate([$this->runOf('a', $f), $this->runOf('b', $f)], $idx);
        $without = $this->engine->consolidate([$this->runOf('a', $f), $this->runOf('b', $f)], $this->index());

        $this->assertSame([['code' => 'K', 'ref' => 'K', 'flag' => 'critical_high'], ['code' => 'MCH', 'ref' => 'MCH', 'flag' => 'low']], collect($with['breakdown']['missed_flags'])->sortBy('code')->values()->all());
        $this->assertEqualsWithDelta($without['score'] - $with['score'], 0.15 + 0.03 - 0.03, 0.2);
        $this->assertLessThan($without['score'], $with['score']);
        $this->assertContains('lab_flags_not_mentioned', $with['breakdown']['caps']);
    }

    public function test_a_critical_lab_flag_forces_critical_urgency_on_its_finding(): void
    {
        $idx = $this->index(['HB' => ['parameter_id' => 'p-hb', 'base_code' => 'HB', 'name' => 'HB', 'test_code' => 'T', 'flag' => 'critical_low', 'value_numeric' => '5.0', 'value_text' => null, 'unit' => null, 'delta_flag' => false, 'is_critical' => true]]);
        $r = $this->engine->consolidate([$this->runOf('a', [$this->finding('HB', 'low', urgency: 'routine')]), $this->runOf('b', [$this->finding('HB', 'low', urgency: 'soon')])], $idx);
        $this->assertSame('critical', $r['findings'][0]['urgency']);
    }

    public function test_no_findings_with_an_abnormal_lab_picture_is_low_and_a_clean_picture_is_not(): void
    {
        $abnormal = $this->engine->consolidate([$this->runOf('a', []), $this->runOf('b', [])], $this->index());
        $this->assertSame('low', $abnormal['label']);
        $this->assertNotEmpty($abnormal['breakdown']['missed_flags']);

        $clean = $this->index(['HB' => ['parameter_id' => 'p-hb', 'base_code' => 'HB', 'name' => 'HB', 'test_code' => 'T', 'flag' => 'normal', 'value_numeric' => '14', 'value_text' => null, 'unit' => null, 'delta_flag' => false, 'is_critical' => false]]);
        unset($clean['MCV'], $clean['MCH']);
        $r = $this->engine->consolidate([$this->runOf('a', []), $this->runOf('b', [])], $clean);
        $this->assertSame('high', $r['label']);
    }

    public function test_label_thresholds(): void
    {
        $this->assertSame('high', ConfidenceEngine::label(0.8));
        $this->assertSame('medium', ConfidenceEngine::label(0.79));
        $this->assertSame('medium', ConfidenceEngine::label(0.5));
        $this->assertSame('low', ConfidenceEngine::label(0.499));
    }

    public function test_followup_codes_are_unioned_and_urgency_is_the_highest(): void
    {
        $a = $this->finding('HB', 'low', urgency: 'soon');
        $a['followup_test_codes'] = ['ferritin'];
        $b = $this->finding('HB', 'low', urgency: 'urgent');
        $b['followup_test_codes'] = ['TIBC'];
        $f = $this->engine->consolidate([$this->runOf('a', [$a]), $this->runOf('b', [$b])], $this->index())['findings'][0];
        $this->assertSame(['FERRITIN', 'TIBC'], $f['followup_codes']);
        $this->assertSame('urgent', $f['urgency']);
    }
}
