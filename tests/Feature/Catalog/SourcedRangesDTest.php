<?php

namespace Tests\Feature\Catalog;

use App\Support\Lab\RangeProvenance;
use Database\Seeders\TestCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Admin\AdminTestCase;

/** Batch D (database/seeders/Catalog/sourced_ranges_d.php): consensus ranges, each backed by at least two named sources with a URL. */
class SourcedRangesDTest extends AdminTestCase
{
    use RefreshDatabase;

    private const UNITS = [
        'CBC.RDWSD' => 'fL', 'DDIMER.DDIMER' => 'ng/mL FEU', 'PROTC.PROTC' => '%', 'FXI.FXI' => '%',
        'CSF-LAC.CSF-LAC' => 'mmol/L', 'U24ACR.U24A-A' => 'mg/24h',
    ];

    private function data(): array
    {
        return require database_path('seeders/Catalog/sourced_ranges_d.php');
    }

    private function rows(): Collection
    {
        $c = $this->lab['company']->id;
        (new TestCatalogSeeder)->seedCompany($c);

        return DB::table('reference_ranges as r')->join('test_parameters as p', 'p.id', '=', 'r.parameter_id')->join('tests as t', 't.id', '=', 'p.test_id')
            ->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->where('r.company_id', $c)->whereNull('r.deleted_at')->whereNull('p.deleted_at')->whereNull('t.deleted_at')
            ->get(['t.code as tc', 'p.code as pc', 'u.code as unit', 'r.sex', 'r.age_min_days as a0', 'r.age_max_days as a1',
                'r.low', 'r.high', 'r.text_range', 'r.source_type', 'r.citation', 'r.verified_from_primary_source', 'r.condition']);
    }

    public function test_every_source_names_at_least_two_urls_and_the_standard_caveat(): void
    {
        $d = $this->data();
        $this->assertSame(array_keys($d['ranges']), array_keys(self::UNITS));
        foreach ($d['sources'] as $k => $s) {
            $this->assertContains($s['type'], RangeProvenance::TYPES, $k);
            $this->assertGreaterThanOrEqual(2, preg_match_all('#https?://\S+#', $s['citation']), "$k needs at least two source URLs");
            $this->assertStringContainsString('each lab must verify with its own method', $s['citation'], $k);
            $this->assertStringContainsString('Looked up 2026-12-20', $s['citation'], $k);
            $this->assertDoesNotMatchRegularExpression('/\b(doi|pmid)\b/i', $s['citation'], $k);
        }
        $used = [];
        foreach ($d['ranges'] as $key => $list) {
            foreach ($list as [$spec, $src]) {
                $used[$src] = true;
                $this->assertArrayHasKey($src, $d['sources'], $key);
                $this->assertMatchesRegularExpression('/^[AMF] \d+[dmy]-(\d+[dmy])? (\S+) (\S+)$/', $spec, "$key: $spec");
                [, , $lo, $hi] = explode(' ', $spec);
                if ($lo !== '-' && $hi !== '-') {
                    $this->assertLessThanOrEqual((float) $hi, (float) $lo, "$key low > high");
                }
            }
        }
        $this->assertSame(array_keys($d['sources']), array_keys($used));
    }

    public function test_seeded_bands_are_needs_review_unverified_unit_matched_and_never_overlap(): void
    {
        $d = $this->data();
        $rows = $this->rows();
        foreach ($d['ranges'] as $key => $list) {
            [$tc, $pc] = explode('.', $key, 2);
            $param = $rows->where('tc', $tc)->where('pc', $pc);
            $this->assertSame(self::UNITS[$key], $param->first()->unit, "$key unit");
            foreach ($list as [$spec, $src]) {
                $tok = explode(' ', $spec);
                $num = fn ($v) => $v === '-' ? null : (float) $v;
                $row = $param->first(fn ($r) => $r->citation === $d['sources'][$src]['citation']
                    && ($num($tok[2]) === null ? $r->low === null : (float) $r->low === $num($tok[2]))
                    && ($num($tok[3]) === null ? $r->high === null : (float) $r->high === $num($tok[3])));
                $this->assertNotNull($row, "$key: band $spec not seeded");
                $this->assertSame('needs_review', $row->condition, $key);
                $this->assertFalse((bool) $row->verified_from_primary_source, $key);
                $this->assertSame($d['sources'][$src]['type'], $row->source_type, $key);
            }
            $bands = $param->values();
            foreach ($bands as $i => $a) {
                foreach ($bands->slice($i + 1) as $b) {
                    if ($a->sex !== $b->sex && $a->sex !== 'any' && $b->sex !== 'any') {
                        continue;
                    }
                    $this->assertTrue($a->a0 >= ($b->a1 ?? PHP_INT_MAX) || $b->a0 >= ($a->a1 ?? PHP_INT_MAX), "$key: bands overlap");
                }
            }
        }
    }
}
