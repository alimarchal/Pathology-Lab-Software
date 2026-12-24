<?php

namespace Tests\Feature\Results;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** The delta check compares like with like: an earlier value in another unit is converted first, or not compared at all. */
class DeltaCheckUnitTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    /** Enters 14 g/dL for a patient whose approved earlier result is 140 g/L; returns the stored delta. */
    private function deltaAfter140GramPerLitre(bool $conversionDefined): object
    {
        $lab = $this->bootLab();
        $this->openShift($lab);
        $cid = $lab['company']->id;
        $patient = $this->patient($lab, []);

        if ($conversionDefined) {
            $this->asSystem(function () use ($cid) {
                $gl = $this->ins('units', ['company_id' => $cid, 'code' => 'g/L', 'name' => 'g/L']);
                $gdl = DB::table('units')->where('company_id', $cid)->where('code', 'g/dL')->value('id');
                $this->ins('unit_conversions', ['company_id' => $cid, 'analyte_code' => 'HB', 'conventional_unit_id' => $gdl, 'si_unit_id' => $gl, 'factor' => 10, 'offset_value' => 0]);
            });
        }

        $enter = function () use ($lab, $patient): string {
            $order = $this->as($lab['reception'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'items' => [['type' => 'test', 'id' => $lab['hb']->id]]])->assertCreated()->json('data.order.id');
            $item = (string) $this->asSystem(fn () => DB::table('order_items')->where('order_id', $order)->value('id'));
            $this->as($lab['tech'])->postJson("/lab/orders/{$order}/results", ['mode' => 'enter', 'entries' => [['order_item_id' => $item, 'parameter_id' => $lab['params']['hb'], 'value' => '14']]])->assertOk();

            return $item;
        };

        $first = $enter();
        $this->asSystem(fn () => DB::table('results')->where('order_item_id', $first)->update([
            'value_text' => '140', 'value_numeric' => 140, 'unit_snapshot' => 'g/L', 'status' => 'approved',
            'verified_at' => now(), 'verified_by' => $lab['path']->id, 'approved_at' => now(), 'approved_by' => $lab['path']->id,
        ]));
        $second = $enter();

        return $this->asSystem(fn () => DB::table('results')->where('order_item_id', $second)->first(['delta_percent', 'delta_flag', 'previous_result_id']));
    }

    public function test_a_defined_conversion_is_applied_before_comparing(): void
    {
        $r = $this->deltaAfter140GramPerLitre(true);
        $this->assertNotNull($r->delta_percent);
        $this->assertEqualsWithDelta(0, (float) $r->delta_percent, 0.01);
        $this->assertFalse((bool) $r->delta_flag);
    }

    public function test_without_a_conversion_there_is_no_false_alarm(): void
    {
        $r = $this->deltaAfter140GramPerLitre(false);
        $this->assertNotNull($r->previous_result_id, 'still linked, so the earlier value can be read');
        $this->assertNull($r->delta_percent);
        $this->assertFalse((bool) $r->delta_flag);
    }
}
