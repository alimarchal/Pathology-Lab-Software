<?php

namespace Tests\Feature\Results;

use App\Services\Results\ResultComputer;
use App\Services\Results\ResultSheetService;
use App\Services\Results\SheetLoader;
use App\Support\Lab\ReferenceRangeSelector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/**
 * Data-audit resolution: a child who falls outside every stored band of a numeric parameter is told so explicitly
 * ("No validated paediatric reference range: refer to age-specific source"); the adult range is never used as a stand-in and nothing is flagged.
 */
class PaediatricRangeGapTest extends TestCase
{
    use BuildsSplitFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->createLab('Paeds Lab');
    }

    /** an order holding only the CBC line (no results yet), for a patient born $years ago; the Hb parameter carries the given bands */
    private function orderFor(int $years, array $bands): array
    {
        $cid = $this->lab['company']->id;
        $cat = $this->splitCatalog($this->lab);
        $hb = $cat['params']['hb'];
        $this->asSystem(function () use ($cid, $hb, $bands) {
            DB::table('reference_ranges')->where('parameter_id', $hb)->delete();
            foreach ($bands as [$sex, $min, $max, $low, $high, $text]) {
                $this->ins('reference_ranges', ['company_id' => $cid, 'parameter_id' => $hb, 'sex' => $sex, 'age_min_days' => $min, 'age_max_days' => $max, 'low' => $low, 'high' => $high, 'text_range' => $text, 'condition' => 'needs_review']);
            }
        });
        $patient = $this->patientFor($this->lab, ['sex' => 'female', 'dob' => now()->subYears($years)->subDays(30)->toDateString()]);
        $x = $this->visit($this->lab, $patient, ['radiology' => null, 'chemistry' => null, 'haematology' => null]);
        $this->asSystem(fn () => $this->ins('order_items', ['company_id' => $cid, 'order_id' => $x['order']->id, 'item_type' => 'test', 'test_id' => $cat['tests']['cbc'], 'list_price' => 500, 'status' => 'in_progress']));

        return [$x['order'], $hb];
    }

    private function hbRow($order): array
    {
        $sheet = $this->inLab($this->lab, fn () => app(ResultSheetService::class)->load($order, $this->lab['owner']));

        return collect($sheet['departments'])->flatMap(fn ($d) => $d['sections'])->flatMap(fn ($s) => $s['rows'])->firstWhere('name', 'Hemoglobin (Hb)');
    }

    public function test_a_child_outside_every_band_gets_the_explicit_text_not_the_adult_range(): void
    {
        [$order] = $this->orderFor(5, [['female', 6570, null, 12, 15, null]]);

        $row = $this->hbRow($order);
        $this->assertSame(ReferenceRangeSelector::NO_PAEDIATRIC_TEXT, $row['reference']['text']);
        $this->assertNull($row['reference']['low'] ?? null);
        $this->assertNull($row['reference']['high'] ?? null);
        $this->assertNull($row['reference']['range_id'], 'no range id is recorded against a gap');
    }

    public function test_the_stored_result_snapshot_carries_the_text_and_no_numbers_so_nothing_is_flagged(): void
    {
        [$order, $hb] = $this->orderFor(5, [['female', 6570, null, 12, 15, null]]);
        $ctx = $this->inLab($this->lab, fn () => app(SheetLoader::class)->load($order->id));
        $p = collect($ctx->paramsByTest)->flatten()->firstWhere('id', $hb);

        $one = $this->inLab($this->lab, fn () => app(ResultComputer::class)->one($ctx, $p, '4.1'));
        $this->assertSame(ReferenceRangeSelector::NO_PAEDIATRIC_TEXT, $one['ref_text']);
        $this->assertNull($one['reference_range_id']);
        $this->assertNull($one['ref_low']);
        $this->assertNull($one['ref_high']);
        $this->assertNotContains($one['flag'], ['low', 'high', 'critical_low', 'critical_high']);
    }

    public function test_adults_and_children_inside_a_band_keep_their_ranges(): void
    {
        [$adult] = $this->orderFor(30, [['female', 6570, null, 12, 15, null]]);
        $this->assertSame('12 - 15', $this->hbRow($adult)['reference']['text']);

        [$child] = $this->orderFor(5, [['any', 1825, 4380, 11.5, 14.5, null], ['female', 6570, null, 12, 15, null]]);
        $this->assertSame('11.5 - 14.5', $this->hbRow($child)['reference']['text']);
    }

    public function test_a_text_only_band_from_the_audit_is_shown_as_stored(): void
    {
        [$child] = $this->orderFor(5, [['any', 1825, 4380, null, null, ReferenceRangeSelector::NO_PAEDIATRIC_TEXT], ['female', 6570, null, 12, 15, null]]);
        $row = $this->hbRow($child);
        $this->assertSame(ReferenceRangeSelector::NO_PAEDIATRIC_TEXT, $row['reference']['text']);
    }

    public function test_a_parameter_without_any_range_stays_blank_for_a_child(): void
    {
        [$child] = $this->orderFor(5, []);
        $this->assertNull($this->hbRow($child)['reference']['text']);
    }
}
