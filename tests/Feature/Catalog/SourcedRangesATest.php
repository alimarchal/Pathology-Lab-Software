<?php

namespace Tests\Feature\Catalog;

use App\Support\Lab\RangeProvenance;
use Database\Seeders\TestCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Batch A of the web-sourced reference ranges (database/seeders/Catalog/sourced_ranges_a.php): counts, ordered limits, no band overlap,
 * unit equal to the unit the source prints, and a citation with source + URL + look-up date on every shipped row, all needs_review.
 */
class SourcedRangesATest extends AdminTestCase
{
    use RefreshDatabase;

    private const UNITS = [
        'LITH.LITH' => 'mmol/L', 'AMIKA.AMIKAP' => 'ug/mL', 'AMIKA.AMIKAT' => 'ug/mL', 'GENTA.GENTAP' => 'ug/mL', 'GENTA.GENTAT' => 'ug/mL',
        'PHENOB.PHENOB' => 'ug/mL', 'VALP.VALP' => 'ug/mL', 'THEO.THEO' => 'ug/mL', 'AMMONIA.AMMONIA' => 'umol/L', 'MG.MG' => 'mg/dL',
        'FE.FE' => 'ug/dL', 'IRON.FE' => 'ug/dL', 'IRON.TIBC' => 'ug/dL', 'TIBC.TIBC' => 'ug/dL',
    ];

    private function data(): array
    {
        return require database_path('seeders/Catalog/sourced_ranges_a.php');
    }

    private function rows(): Collection
    {
        $c = $this->lab['company']->id;
        (new TestCatalogSeeder)->seedCompany($c);

        return DB::table('reference_ranges as r')->join('test_parameters as p', 'p.id', '=', 'r.parameter_id')->join('tests as t', 't.id', '=', 'p.test_id')
            ->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->where('r.company_id', $c)->whereNull('r.deleted_at')->whereNull('p.deleted_at')->whereNull('t.deleted_at')
            ->get(['t.code as tc', 'p.code as pc', 'u.code as unit', 'r.sex', 'r.age_min_days as a0', 'r.age_max_days as a1', 'r.low', 'r.high',
                'r.critical_low', 'r.critical_high', 'r.text_range', 'r.source_type', 'r.citation', 'r.verified_from_primary_source', 'r.condition']);
    }

    public function test_data_file_counts_sources_and_unit_map_agree(): void
    {
        $d = $this->data();
        $this->assertSame(array_keys($d['ranges']), array_keys(self::UNITS));
        $this->assertSame(18, array_sum(array_map('count', $d['ranges'])));
        $this->assertCount(10, $d['sources']);
        foreach ($d['sources'] as $k => $s) {
            $this->assertContains($s['type'], RangeProvenance::TYPES, $k);
            $this->assertNotContains($s['type'], ['unverified', 'manufacturer_insert_required'], $k);
            $this->assertMatchesRegularExpression('#https://medlineplus\.gov/[a-z0-9./_-]+#i', $s['citation'], "$k has no URL");
            $this->assertStringContainsString('Looked up 2026-12-20', $s['citation'], $k);
            $this->assertStringContainsString('Pathologist to verify', $s['citation'], $k);
        }
        foreach ($d['ranges'] as $key => $list) {
            foreach ($list as [$spec, $src]) {
                $this->assertArrayHasKey($src, $d['sources'], $key);
                $this->assertMatchesRegularExpression('/^[AMF] \d+[dmy]-(\d+[dmy])? (\S+) (\S+)$/', $spec, "$key: $spec");
                [, , $lo, $hi] = explode(' ', $spec);
                $this->assertLessThanOrEqual((float) $hi, (float) $lo, "$key: $spec low > high");
            }
        }
    }

    public function test_every_batch_a_range_ships_needs_review_with_citation_and_matching_unit(): void
    {
        $d = $this->data();
        $rows = $this->rows();
        $seen = 0;
        foreach ($d['ranges'] as $key => $list) {
            [$tc, $pc] = explode('.', $key, 2);
            $param = $rows->where('tc', $tc)->where('pc', $pc);
            $this->assertTrue($param->isNotEmpty(), $key);
            $this->assertSame(self::UNITS[$key], $param->first()->unit, "$key unit");
            foreach ($list as [$spec, $src]) {
                $tok = explode(' ', $spec);
                $sex = ['A' => 'any', 'M' => 'male', 'F' => 'female'][$tok[0]];
                $row = $param->first(fn ($r) => $r->citation === $d['sources'][$src]['citation'] && $r->sex === $sex
                    && (float) $r->low === (float) $tok[2] && (float) $r->high === (float) $tok[3]);
                $this->assertNotNull($row, "$key: $spec not seeded");
                $this->assertSame('needs_review', $row->condition);
                $this->assertFalse((bool) $row->verified_from_primary_source);
                $this->assertSame('textbook', $row->source_type);
                $this->assertNull($row->text_range);
                $this->assertNull($row->critical_low);
                $this->assertNull($row->critical_high);
                $this->assertStringContainsString('https://', $row->citation);
                $seen++;
            }
        }
        $this->assertSame(18, $seen);
    }

    public function test_bands_never_overlap_and_unsourced_populations_keep_their_text_rows(): void
    {
        $rows = $this->rows();
        foreach (array_keys($this->data()['ranges']) as $key) {
            [$tc, $pc] = explode('.', $key, 2);
            $bands = $rows->where('tc', $tc)->where('pc', $pc)->values();
            foreach ($bands as $i => $a) {
                foreach ($bands->slice($i + 1) as $b) {
                    if ($a->sex !== $b->sex && $a->sex !== 'any' && $b->sex !== 'any') {
                        continue;
                    }
                    $this->assertTrue($a->a0 >= ($b->a1 ?? PHP_INT_MAX) || $b->a0 >= ($a->a1 ?? PHP_INT_MAX), "$key bands overlap");
                }
            }
        }
        // iron under 18 y stays a text-only row: the source states adult values only
        $young = $rows->where('tc', 'IRON')->where('pc', 'FE')->where('a0', 0);
        $this->assertTrue($young->isNotEmpty());
        $this->assertNull($young->first()->low);
    }

    public function test_method_dependent_analytes_are_text_only_or_needs_review_with_method_note(): void
    {
        $rows = $this->rows();
        foreach (['TSH.TSH', 'FT4.FT4', 'PSA.PSA', 'CEA.CEA', 'ALT.ALT', 'AST.AST', 'DIGOX.DIGOX', 'TP.TP', 'CORT.CORTAM', 'B12.B12'] as $key) {
            [$tc, $pc] = explode('.', $key, 2);
            foreach ($rows->where('tc', $tc)->where('pc', $pc) as $r) {
                $this->assertFalse((bool) $r->verified_from_primary_source, "$key must never be verified");
                if ($r->low === null && $r->high === null) {
                    continue; // text-only stays allowed
                }
                $this->assertSame('needs_review', $r->condition, "$key numeric range must need review");
                $this->assertStringContainsString('https://', (string) $r->citation, "$key needs a source URL");
                $this->assertMatchesRegularExpression('/varies by (method|manufacturer)|verify with (its|your) own method|replace with your insert/i', (string) $r->citation, "$key lacks the method note");
            }
        }
    }
}
