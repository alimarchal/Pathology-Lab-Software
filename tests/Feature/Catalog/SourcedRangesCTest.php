<?php

namespace Tests\Feature\Catalog;

use App\Support\Lab\RangeProvenance;
use Database\Seeders\TestCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Admin\AdminTestCase;

/** Batch C of the web-sourced ranges (database/seeders/Catalog/sourced_ranges_c.php): consensus ranges, each backed by at least two public sources. */
class SourcedRangesCTest extends AdminTestCase
{
    use RefreshDatabase;

    private const UNITS = [
        'OGTT-INS.OGI-G0' => 'mg/dL', 'OGTT-INS.OGI-G120' => 'mg/dL', 'TFT.T4' => 'ug/dL', 'T4.T4' => 'ug/dL',
        'TSH.TSH' => 'uIU/mL', 'TFT.TSH' => 'uIU/mL', 'TFT-FREE.TSH' => 'uIU/mL', 'PCOS.TSH' => 'uIU/mL', 'FERTW.TSH' => 'uIU/mL',
        'B12.B12' => 'pg/mL', 'FOLATE.FOLATE' => 'ng/mL', 'CEA.CEA' => 'ng/mL', 'TM-FEM.CEA' => 'ng/mL', 'TM-MALE.CEA' => 'ng/mL',
        'CA199.CA199' => 'U/mL', 'ACE.ACE' => 'U/L', 'LIPID.VLDL' => 'mg/dL',
    ];

    private function data(): array
    {
        return require database_path('seeders/Catalog/sourced_ranges_c.php');
    }

    private function rows(): Collection
    {
        $c = $this->lab['company']->id;
        (new TestCatalogSeeder)->seedCompany($c);

        return DB::table('reference_ranges as r')->join('test_parameters as p', 'p.id', '=', 'r.parameter_id')->join('tests as t', 't.id', '=', 'p.test_id')
            ->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->where('r.company_id', $c)->whereNull('r.deleted_at')->whereNull('p.deleted_at')->whereNull('t.deleted_at')
            ->get(['t.code as tc', 'p.code as pc', 'p.result_type', 'u.code as unit', 'r.sex', 'r.age_min_days as a0', 'r.age_max_days as a1',
                'r.low', 'r.high', 'r.critical_low', 'r.critical_high', 'r.text_range', 'r.source_type', 'r.citation', 'r.verified_from_primary_source', 'r.condition']);
    }

    public function test_the_data_file_is_well_formed_and_every_source_names_at_least_two_urls(): void
    {
        $d = $this->data();
        $this->assertSame(array_keys($d['ranges']), array_keys(self::UNITS), 'every key needs its expected unit in this test');
        foreach ($d['sources'] as $k => $s) {
            $this->assertContains($s['type'], RangeProvenance::TYPES, $k);
            $this->assertNotContains($s['type'], ['unverified', 'manufacturer_insert_required'], $k);
            $this->assertGreaterThanOrEqual(2, preg_match_all('#https://\S+#', $s['citation']), "$k needs at least two source URLs");
            $this->assertStringContainsString('Looked up 2026-12-20', $s['citation'], $k);
            $this->assertStringContainsString('Pathologist to verify', $s['citation'], $k);
            $this->assertStringContainsString('each lab must verify with its own method/insert', $s['citation'], $k);
            $this->assertDoesNotMatchRegularExpression('/\b(doi|pmid|pp?\.\s*\d|page\s+\d|vol\.)/i', $s['citation'], $k);
        }
        $used = [];
        foreach ($d['ranges'] as $key => $list) {
            foreach ($list as [$spec, $src]) {
                $used[$src] = true;
                $this->assertArrayHasKey($src, $d['sources'], "$key uses an unknown source");
                $this->assertMatchesRegularExpression('/^[AMF] \d+[dmy]-(\d+[dmy])? (\S+) (\S+)$/', $spec, "$key: $spec");
                [, , $lo, $hi] = explode(' ', $spec);
                $this->assertFalse($lo === '-' && $hi === '-', "$key: $spec has no limit");
                if ($lo !== '-' && $hi !== '-') {
                    $this->assertLessThanOrEqual((float) $hi, (float) $lo, "$key: $spec low > high");
                }
            }
        }
        $this->assertSame(array_keys($d['sources']), array_keys($used), 'every source is used and none is missing');
    }

    public function test_every_batch_c_band_is_seeded_needs_review_unverified_with_unit_and_citation(): void
    {
        $d = $this->data();
        $rows = $this->rows();
        $seen = 0;
        foreach ($d['ranges'] as $key => $list) {
            [$tc, $pc] = explode('.', $key, 2);
            $param = $rows->where('tc', $tc)->where('pc', $pc);
            $this->assertTrue($param->isNotEmpty(), "$key has no range rows");
            $this->assertSame(self::UNITS[$key], $param->first()->unit, "$key unit differs from the unit the sourced numbers use");
            $this->assertContains($param->first()->result_type, ['numeric', 'formula'], $key);
            foreach ($list as [$spec, $src]) {
                $tok = explode(' ', $spec);
                $num = fn ($v) => $v === '-' ? null : (float) $v;
                $row = $param->first(fn ($r) => $r->citation === $d['sources'][$src]['citation']
                    && ($num($tok[2]) === null ? $r->low === null : (float) $r->low === $num($tok[2]))
                    && ($num($tok[3]) === null ? $r->high === null : (float) $r->high === $num($tok[3]))
                    && $r->sex === ['A' => 'any', 'M' => 'male', 'F' => 'female'][$tok[0]]);
                $this->assertNotNull($row, "$key: band $spec is not in the seeded catalog");
                $this->assertSame($d['sources'][$src]['type'], $row->source_type, $key);
                $this->assertSame('needs_review', $row->condition, $key);
                $this->assertFalse((bool) $row->verified_from_primary_source, $key);
                $this->assertNull($row->text_range, $key);
                $this->assertNull($row->critical_low, "$key: no source states a critical limit");
                $this->assertNull($row->critical_high, $key);
                $seen++;
            }
        }
        $this->assertSame(array_sum(array_map('count', $d['ranges'])), $seen);
    }

    public function test_bands_of_every_batch_c_parameter_are_ordered_and_never_overlap_inside_a_sex(): void
    {
        $rows = $this->rows();
        foreach (array_keys($this->data()['ranges']) as $key) {
            [$tc, $pc] = explode('.', $key, 2);
            $bands = $rows->where('tc', $tc)->where('pc', $pc)->values();
            foreach ($bands as $i => $a) {
                if ($a->low !== null && $a->high !== null) {
                    $this->assertLessThanOrEqual((float) $a->high, (float) $a->low, "$key low > high");
                }
                foreach ($bands->slice($i + 1) as $b) {
                    if ($a->sex !== $b->sex && $a->sex !== 'any' && $b->sex !== 'any') {
                        continue;
                    }
                    $this->assertTrue($a->a0 >= ($b->a1 ?? PHP_INT_MAX) || $b->a0 >= ($a->a1 ?? PHP_INT_MAX), "$key: bands {$a->a0}-{$a->a1} ({$a->sex}) and {$b->a0}-{$b->a1} ({$b->sex}) overlap");
                }
            }
        }
    }

    public function test_analytes_whose_sources_disagree_are_not_shipped(): void
    {
        // ALT/AST/ALP/GGT/LDH/CK/lipase/total protein/PTH/prolactin/testosterone/FT4/FT3/cortisol/PSA: sources found disagree beyond rounding
        foreach (['ALT.ALT', 'AST.AST', 'ALP.ALP', 'GGT.GGT', 'LDH.LDH', 'CK.CK', 'LIP.LIP', 'TP.TP', 'PTH.PTH', 'PRL.PRL', 'TESTO.TESTO', 'FT4.FT4', 'FT3.FT3', 'CORT.CORTAM', 'PSA.PSA'] as $k) {
            $this->assertArrayNotHasKey($k, $this->data()['ranges'], $k);
        }
    }
}
