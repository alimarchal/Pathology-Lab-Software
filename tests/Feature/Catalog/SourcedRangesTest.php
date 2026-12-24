<?php

namespace Tests\Feature\Catalog;

use App\Support\Lab\RangeProvenance;
use Database\Seeders\TestCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Web-sourced numeric reference ranges (database/seeders/Catalog/sourced_ranges.php): every one ships needs_review with a named, citable source,
 * the right unit for its parameter, ordered limits and no overlap. Patient-safety guard: the set only grows through a documented source.
 */
class SourcedRangesTest extends AdminTestCase
{
    use RefreshDatabase;

    /** unit the sourced numbers are expressed in (must equal the seeded parameter unit) */
    private const UNITS = [
        'BIL.DBIL' => 'mg/dL', 'DBIL.DBIL' => 'mg/dL', 'IBIL.DBIL' => 'mg/dL', 'LFT.DBIL' => 'mg/dL',
        'BUN.BUN' => 'mg/dL', 'RFT.BUN' => 'mg/dL', 'UREA-CREAT.BUN' => 'mg/dL',
        'FIBRINO.FIBRINO' => 'mg/dL', 'CAI.CAI' => 'mmol/L', 'ABG.ABGCAI' => 'mmol/L', 'ABG.PO2' => 'mmHg', 'RETIC.RETP' => '%',
        'CS-CSF.CSF-PRO' => 'mg/dL', 'CSF-PRO.CSF-PRO' => 'mg/dL', 'CSF-GLR.GLR-C' => 'mg/dL', 'CSF-CHL.CSF-CHL' => 'mmol/L',
        'U24CREAT.CRCL' => 'mL/min', 'U24ELEC.U24-NA' => 'mmol/24h', 'U24ELEC.U24-K' => 'mmol/24h', 'U24ELEC.U24-CL' => 'mmol/24h',
        'U24CA.U24-UA' => 'mg/24h', 'U24CA.U24-CA' => 'mg/24h', 'UROSM.UROSM' => 'mOsm/kg',
        'VITD.VITD' => 'ng/mL', 'LDL.LDL' => 'mg/dL', 'LIPID.LDL' => 'mg/dL', 'FERR.FERR' => 'ng/mL',
    ];

    private function data(): array
    {
        return require database_path('seeders/Catalog/sourced_ranges.php');
    }

    private function rows(): Collection
    {
        $c = $this->lab['company']->id;
        (new TestCatalogSeeder)->seedCompany($c);

        return DB::table('reference_ranges as r')->join('test_parameters as p', 'p.id', '=', 'r.parameter_id')->join('tests as t', 't.id', '=', 'p.test_id')
            ->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->where('r.company_id', $c)->whereNull('r.deleted_at')->whereNull('p.deleted_at')->whereNull('t.deleted_at')
            ->get(['t.code as tc', 'p.id as pid', 'p.code as pc', 'p.result_type', 'u.code as unit', 'r.sex', 'r.age_min_days as a0', 'r.age_max_days as a1',
                'r.low', 'r.high', 'r.critical_low', 'r.critical_high', 'r.text_range', 'r.source_type', 'r.citation', 'r.source_year', 'r.verified_from_primary_source', 'r.condition']);
    }

    public function test_the_data_file_is_consistent_with_its_own_source_table_and_unit_map(): void
    {
        $d = $this->data();
        $this->assertSame(array_keys($d['ranges']), array_keys(self::UNITS), 'every sourced parameter needs its expected unit in this test');
        foreach ($d['sources'] as $k => $s) {
            $this->assertContains($s['type'], RangeProvenance::TYPES, $k);
            $this->assertNotSame('unverified', $s['type'], "$k must name a real source type");
            $this->assertNotSame('manufacturer_insert_required', $s['type'], $k);
            $this->assertMatchesRegularExpression('#https?://[a-z0-9./_:-]+#i', $s['citation'], "$k citation has no URL");
            $this->assertStringContainsString('Looked up', $s['citation'], "$k citation has no look-up date");
            $this->assertStringContainsString('Pathologist to verify', $s['citation'], $k);
            $this->assertDoesNotMatchRegularExpression('/\b(doi|pmid|pp?\.\s*\d|page\s+\d|vol\.)/i', $s['citation'], $k);
        }
        foreach ($d['ranges'] as $key => $list) {
            foreach ($list as [$spec, $src]) {
                $this->assertArrayHasKey($src, $d['sources'], "$key uses an unknown source");
                $this->assertMatchesRegularExpression('/^[AMF] \d+[dmy]-(\d+[dmy])? (\S+) (\S+)( \S+ \S+)?$/', $spec, "$key: $spec");
            }
        }
    }

    public function test_every_sourced_range_ships_needs_review_unverified_with_its_citation_and_the_right_unit(): void
    {
        $d = $this->data();
        $rows = $this->rows();
        $seen = 0;

        foreach ($d['ranges'] as $key => $list) {
            [$tc, $pc] = explode('.', $key, 2);
            $param = $rows->where('tc', $tc)->where('pc', $pc);
            $this->assertTrue($param->isNotEmpty(), "$key has no range rows at all");
            $this->assertSame(self::UNITS[$key], $param->first()->unit, "$key unit differs from the unit the sourced numbers use");
            $this->assertContains($param->first()->result_type, ['numeric', 'formula'], $key);

            foreach ($list as [$spec, $src]) {
                $tok = preg_split('/\s+/', $spec);
                $num = fn ($v) => $v === '-' ? null : (float) $v;
                $row = $param->first(fn ($r) => $r->source_type === $d['sources'][$src]['type'] && $r->citation === $d['sources'][$src]['citation']
                    && ($num($tok[2]) === null ? $r->low === null : (float) $r->low === $num($tok[2]))
                    && ($num($tok[3]) === null ? $r->high === null : (float) $r->high === $num($tok[3]))
                    && $r->sex === ['A' => 'any', 'M' => 'male', 'F' => 'female'][$tok[0]]);
                $this->assertNotNull($row, "$key: sourced band $spec is not in the seeded catalog");
                $this->assertSame('needs_review', $row->condition, $key);
                $this->assertFalse((bool) $row->verified_from_primary_source, $key);
                $this->assertNull($row->text_range, $key);
                $this->assertNull($row->critical_low, "$key: no source states a critical limit, none may be shipped");
                $this->assertNull($row->critical_high, $key);
                $this->assertSame($d['sources'][$src]['year'], $row->source_year === null ? null : (int) $row->source_year, $key);
                $seen++;
            }
        }

        $this->assertSame(array_sum(array_map('count', $d['ranges'])), $seen);
        $this->assertGreaterThanOrEqual(29, $seen);
    }

    public function test_limits_are_ordered_bands_never_overlap_and_a_sourced_band_leaves_no_gap_filler_behind(): void
    {
        $rows = $this->rows();
        $d = $this->data();

        // every live row of every parameter: low <= high, critical limits ordered around the limits
        foreach ($rows as $r) {
            if ($r->low !== null && $r->high !== null) {
                $this->assertLessThanOrEqual((float) $r->high, (float) $r->low, "{$r->tc}.{$r->pc} low > high");
            }
            if ($r->critical_low !== null && $r->low !== null) {
                $this->assertLessThanOrEqual((float) $r->low, (float) $r->critical_low, "{$r->tc}.{$r->pc} critical_low > low");
            }
            if ($r->critical_high !== null && $r->high !== null) {
                $this->assertGreaterThanOrEqual((float) $r->high, (float) $r->critical_high, "{$r->tc}.{$r->pc} critical_high < high");
            }
        }

        // bands of the sourced parameters: no overlap within a sex, and none between 'any' and a specific sex (the selector would be ambiguous)
        foreach (array_keys($d['ranges']) as $key) {
            [$tc, $pc] = explode('.', $key, 2);
            $bands = $rows->where('tc', $tc)->where('pc', $pc)->values();
            foreach ($bands as $i => $a) {
                foreach ($bands->slice($i + 1) as $b) {
                    if ($a->sex !== $b->sex && $a->sex !== 'any' && $b->sex !== 'any') {
                        continue;
                    }
                    $aEnd = $a->a1 ?? PHP_INT_MAX;
                    $bEnd = $b->a1 ?? PHP_INT_MAX;
                    $this->assertTrue($a->a0 >= $bEnd || $b->a0 >= $aEnd, "$key: bands {$a->a0}-{$a->a1} ({$a->sex}) and {$b->a0}-{$b->a1} ({$b->sex}) overlap");
                }
            }
        }
    }

    public function test_every_numeric_range_in_the_catalog_has_a_source_type_and_a_citation_and_none_is_verified(): void
    {
        $rows = $this->rows();
        // rows without any citation are the generic lab fixture of AdminTestCase (HB, WBC, GLU ...), not catalog rows
        $numeric = $rows->filter(fn ($r) => ($r->low !== null || $r->high !== null) && $r->citation !== null);

        // the catalog ships 181 numeric rows (152 before the sourced set); the floor guards against accidental loss (fixture rows have no citation)
        $this->assertGreaterThanOrEqual(175, $numeric->count());
        foreach ($numeric as $r) {
            $this->assertContains($r->source_type, RangeProvenance::TYPES);
            $this->assertNotEmpty($r->citation, "{$r->tc}.{$r->pc}");
            $this->assertFalse((bool) $r->verified_from_primary_source);
            $this->assertSame('needs_review', $r->condition);
        }
    }

    public function test_reseeding_is_idempotent_and_keeps_the_sourced_provenance(): void
    {
        $c = $this->lab['company']->id;
        (new TestCatalogSeeder)->seedCompany($c);
        $before = DB::table('reference_ranges')->where('company_id', $c)->whereNull('deleted_at')->count();
        (new TestCatalogSeeder)->seedCompany($c, true);

        $this->assertSame($before, DB::table('reference_ranges')->where('company_id', $c)->whereNull('deleted_at')->count());
        $this->assertSame(0, DB::table('reference_ranges')->where('company_id', $c)->whereNull('deleted_at')->where('citation', 'like', '%Looked up%')->whereNotIn('source_type', ['textbook', 'who'])->count());
        $own = array_column($this->data()['sources'], 'citation');
        $this->assertSame(29, DB::table('reference_ranges')->where('company_id', $c)->whereNull('deleted_at')->whereIn('citation', $own)->count());
    }
}
