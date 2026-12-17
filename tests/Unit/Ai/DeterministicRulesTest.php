<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\DeterministicRules;
use PHPUnit\Framework\TestCase;

class DeterministicRulesTest extends TestCase
{
    private function idx(array $rows): array
    {
        $out = [];

        foreach ($rows as $code => [$value, $flag]) {
            $out[$code] = ['parameter_id' => $code, 'base_code' => $code, 'name' => $code, 'test_code' => 'T', 'flag' => $flag, 'value_numeric' => (string) $value, 'value_text' => null, 'unit' => null, 'delta_flag' => false, 'is_critical' => str_starts_with((string) $flag, 'critical')];
        }

        return $out;
    }

    private function clusters(array $rows): array
    {
        return array_column((new DeterministicRules)->evaluate($this->idx($rows))['patterns'], 'cluster');
    }

    public function test_microcytic_hypochromic_pattern_needs_low_hb_mcv_and_mch_or_mchc(): void
    {
        $this->assertSame(['microcytic_anaemia'], $this->clusters(['HGB' => [8, 'low'], 'MCV' => [68, 'low'], 'MCH' => [21, 'low']]));
        $this->assertSame(['microcytic_anaemia'], $this->clusters(['HB' => [8, 'low'], 'MCV' => [68, 'low'], 'MCHC' => [29, 'low']]));
        $this->assertSame([], $this->clusters(['HB' => [8, 'low'], 'MCV' => [68, 'low']]));
        $this->assertSame(['macrocytic_anaemia'], $this->clusters(['HB' => [8, 'low'], 'MCV' => [112, 'high']]));
        $this->assertSame(['normocytic_anaemia'], $this->clusters(['HB' => [8, 'low'], 'MCV' => [90, 'normal']]));
    }

    public function test_liver_renal_lipid_thyroid_wbc_patterns(): void
    {
        $this->assertContains('liver_injury', $this->clusters(['SGPT' => [180, 'high'], 'SGOT' => [90, 'high']]));
        $this->assertContains('liver_injury', $this->clusters(['ALT' => [180, 'high']]));
        $this->assertContains('renal_impairment', $this->clusters(['CREATININE' => [2.8, 'high'], 'UREA' => [90, 'high']]));
        $this->assertContains('dyslipidaemia', $this->clusters(['LDL' => [190, 'high']]));
        $this->assertContains('thyroid_dysfunction', $this->clusters(['TSH' => [0.01, 'low']]));
        $this->assertContains('infection_inflammation', $this->clusters(['WBC' => [18, 'high']]));
        $this->assertContains('cholestasis', $this->clusters(['ALP' => [400, 'high']]));
        $this->assertSame([], $this->clusters(['ALT' => [20, 'normal'], 'HB' => [14, 'normal']]));
    }

    public function test_hba1c_bands_do_not_depend_on_a_lab_flag(): void
    {
        $this->assertContains('dysglycaemia', $this->clusters(['HBA1C' => [5.9, null]]));   // pre-diabetes range
        $this->assertContains('dysglycaemia', $this->clusters(['A1C' => [7.4, null]]));     // diabetes range
        $this->assertNotContains('dysglycaemia', $this->clusters(['HBA1C' => [5.4, null]]));
        $this->assertNotContains('dysglycaemia', $this->clusters(['HBA1C' => [52, null]])); // mmol/mol scale: not interpreted as %
    }

    public function test_check_verdicts(): void
    {
        $r = new DeterministicRules;
        $idx = $this->idx(['HB' => [8, 'low'], 'MCV' => [68, 'low'], 'MCH' => [22, 'low'], 'GLU' => [90, 'normal'], 'NOFLAG' => [5, null]]);
        $ev = $r->evaluate($idx);

        $this->assertSame('agrees', $r->check(['parameter_code' => 'hb', 'direction' => 'low', 'cluster' => 'microcytic_anaemia'], $idx, $ev)['verdict']);
        $this->assertSame(1.0, $r->check(['parameter_code' => 'HB', 'direction' => 'low', 'cluster' => 'microcytic_anaemia'], $idx, $ev)['score']);
        $this->assertSame(0.8, $r->check(['parameter_code' => 'HB', 'direction' => 'low', 'cluster' => 'other'], $idx, $ev)['score']);
        $this->assertSame('agrees', $r->check(['parameter_code' => 'GLU', 'direction' => 'normal', 'cluster' => 'none'], $idx, $ev)['verdict']);
        $this->assertSame('disagrees', $r->check(['parameter_code' => 'GLU', 'direction' => 'low', 'cluster' => 'dysglycaemia'], $idx, $ev)['verdict']);
        $this->assertSame('neutral', $r->check(['parameter_code' => 'NOFLAG', 'direction' => 'high', 'cluster' => 'other'], $idx, $ev)['verdict']);
        $this->assertSame('agrees', $r->check(['parameter_code' => null, 'direction' => 'abnormal', 'cluster' => 'microcytic_anaemia'], $idx, $ev)['verdict']);
        $this->assertSame('neutral', $r->check(['parameter_code' => null, 'direction' => 'abnormal', 'cluster' => 'liver_injury'], $idx, $ev)['verdict']);
    }
}
