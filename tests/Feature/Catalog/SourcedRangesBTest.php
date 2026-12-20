<?php

namespace Tests\Feature\Catalog;

use App\Support\Lab\RangeProvenance;
use Database\Seeders\TestCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Admin\AdminTestCase;

/** Batch B of the web-sourced ranges (database/seeders/Catalog/sourced_ranges_b.php): haematology, coagulation, urine. Same guarantees as SourcedRangesTest. */
class SourcedRangesBTest extends AdminTestCase
{
    use RefreshDatabase;

    private const UNITS = [
        'CBC.NEUP' => '%', 'DLC.NEUP' => '%', 'CBC.LYMP' => '%', 'DLC.LYMP' => '%', 'CBC.MONP' => '%', 'DLC.MONP' => '%',
        'CBC.HB' => 'g/dL', 'CBC.HCT' => '%', 'ESR.ESR' => 'mm/1st hr',
        'HBEP.HBA' => '%', 'HBEP.HBA2' => '%', 'HBEP.HBF' => '%', 'HAPTO.HAPTO' => 'mg/dL', 'AEC.AEC' => '/uL',
        'FDP.FDP' => 'ug/mL', 'FREEHB.FREEHB' => 'mg/dL', 'BTCT.BT' => 'min', 'PT.PT-PAT' => 'sec', 'APTT.APTTT' => 'sec',
        'FACII.FACII' => '%', 'FACV.FACV' => '%', 'FVII.FVII' => '%', 'FVIII.FVIII' => '%', 'FIX.FIX' => '%', 'FACX.FACX' => '%', 'FXII.FXII' => '%',
        'U24CREAT.U24-VOL' => 'mL/24h', 'U24ELEC.U24-VOL' => 'mL/24h', 'U24PRO.U24-VOL' => 'mL/24h', 'U24CA.U24-VOL' => 'mL/24h', 'U24UREA.U24-VOL' => 'mL/24h',
        'U24CREAT.U24-CRE' => 'mg/24h', 'U24ACR.U24A-C' => 'mg/24h', 'U24CA.U24-CIT' => 'mg/24h', 'U5HIAA.U5HIAA' => 'mg/24h', 'U24CU.U24CU' => 'ug/24h', 'UAMY.UAMY' => 'U/L',
    ];

    private function data(): array
    {
        return require database_path('seeders/Catalog/sourced_ranges_b.php');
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

    public function test_the_data_file_is_well_formed_and_every_source_is_citable(): void
    {
        $d = $this->data();
        $this->assertSame(array_keys($d['ranges']), array_keys(self::UNITS), 'every key needs its expected unit in this test');
        $this->assertCount(37, $d['ranges']);
        $this->assertSame(44, array_sum(array_map('count', $d['ranges'])));
        foreach ($d['sources'] as $k => $s) {
            $this->assertContains($s['type'], RangeProvenance::TYPES, $k);
            $this->assertNotContains($s['type'], ['unverified', 'manufacturer_insert_required'], $k);
            $this->assertMatchesRegularExpression('#https://medlineplus\.gov/ency/article/\d+\.htm#', $s['citation'], $k);
            $this->assertStringContainsString('Looked up 2026-12-20', $s['citation'], $k);
            $this->assertStringContainsString('Pathologist to verify', $s['citation'], $k);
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

    public function test_every_batch_b_band_is_seeded_needs_review_unverified_with_unit_and_citation(): void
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
        $this->assertSame(44, $seen);
    }

    public function test_bands_of_every_batch_b_parameter_are_ordered_and_never_overlap_or_leave_a_gap_filler_inside_a_sex(): void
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

    public function test_the_adult_and_paediatric_bands_that_were_not_replaced_stay_text_only(): void
    {
        $rows = $this->rows();
        // the haemoglobin band for 1-6 years has no source in batch B and must stay a placeholder, never a number
        $hb = $rows->where('tc', 'CBC')->where('pc', 'HB')->where('a0', 2190)->where('a1', 4380)->first();
        $this->assertNotNull($hb);
        $this->assertNull($hb->low);
        $this->assertNull($hb->high);
        $this->assertNotNull($hb->text_range);
        // batch B ships no numeric INR / MCV / WBC changes: where two MedlinePlus pages disagree nothing is shipped
        $this->assertArrayNotHasKey('PT.INR', $this->data()['ranges']);
        $this->assertArrayNotHasKey('UPROSPOT.UPROSPOT', $this->data()['ranges']);
    }
}
