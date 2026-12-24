<?php

namespace Tests\Feature\Catalog;

use App\Support\Lab\RangeProvenance;
use Database\Seeders\TestCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Admin\AdminTestCase;

/** Batch E of the consensus ranges (database/seeders/Catalog/sourced_ranges_e.php): immunology cut-offs, vitamins/minerals, drug levels, heavy metals, water arsenic. */
class SourcedRangesETest extends AdminTestCase
{
    use RefreshDatabase;

    private const UNITS = [
        'ASO.ASO' => 'IU/mL', 'RF.RF' => 'IU/mL', 'ANACCP.ANACCP' => 'U/mL', 'HBSAGC.HBSAGI' => 'S/CO',
        'CU.CU' => 'ug/dL', 'SELEN.SELEN' => 'ug/L', 'VITA.VITA' => 'ug/dL', 'VITC.VITC' => 'mg/dL', 'VITB1.VITB1' => 'nmol/L', 'TRF.TRF' => 'mg/dL',
        'PARACET.PARACET' => 'ug/mL', 'COHB.COHB' => '%', 'CADMIUM.CADMIUM' => 'ug/L', 'MERCURY.MERCURY' => 'ug/L', 'WATARS.WATARS' => 'ug/L',
    ];

    private function data(): array
    {
        return require database_path('seeders/Catalog/sourced_ranges_e.php');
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

    public function test_the_data_file_is_well_formed_and_every_source_has_two_urls_and_the_standard_caveat(): void
    {
        $d = $this->data();
        $this->assertSame(array_keys($d['ranges']), array_keys(self::UNITS), 'every key needs its expected unit in this test');
        $used = [];
        foreach ($d['sources'] as $k => $s) {
            $this->assertContains($s['type'], RangeProvenance::TYPES, $k);
            $this->assertNotContains($s['type'], ['unverified', 'manufacturer_insert_required'], $k);
            $this->assertGreaterThanOrEqual(2, preg_match_all('#https?://[^\s;,)]+#', explode('Sources:', $s['citation'])[1] ?? '', $m), "$k needs at least two source URLs");
            $this->assertStringContainsString('looked up 2026-12-20', $s['citation'], $k);
            $this->assertStringContainsString('varies by method and population; each lab must verify with its own method/insert', $s['citation'], $k);
            $this->assertDoesNotMatchRegularExpression('/\b(doi|pmid|pp?\.\s*\d|page\s+\d|vol\.)/i', $s['citation'], $k);
        }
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

    public function test_every_batch_e_band_is_seeded_needs_review_unverified_with_unit_and_citation(): void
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
                $this->assertNull($row->critical_low, $key);
                $this->assertNull($row->critical_high, $key);
                $seen++;
            }
        }
        $this->assertSame(array_sum(array_map('count', $d['ranges'])), $seen);
    }

    public function test_bands_of_every_batch_e_parameter_never_overlap_within_a_sex(): void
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

    public function test_no_key_is_shared_with_another_batch(): void
    {
        $mine = array_keys($this->data()['ranges']);
        foreach (['sourced_ranges', 'sourced_ranges_a', 'sourced_ranges_b', 'sourced_ranges_c', 'sourced_ranges_d'] as $f) {
            $p = database_path("seeders/Catalog/$f.php");
            if (is_file($p)) {
                $this->assertSame([], array_values(array_intersect($mine, array_keys((require $p)['ranges'] ?? []))), "$f duplicates a batch E key");
            }
        }
    }
}
