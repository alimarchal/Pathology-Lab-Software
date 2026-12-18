<?php

namespace Tests\Feature\Results;

use App\Services\Results\ResultSheetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/** The result-sheet JSON carries both unit systems per row (SI / conventional) from the stored factors, never touching stored values. */
class ResultSheetUnitsTest extends TestCase
{
    use BuildsSplitFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->createLab('Units Lab');
    }

    private function convertHb(array $lab): void
    {
        $cid = $lab['company']->id;
        $this->asSystem(function () use ($cid, $lab) {
            $conv = DB::table('units')->where('company_id', $cid)->where('code', 'g/dL')->value('id');
            $si = $this->ins('units', ['company_id' => $cid, 'code' => 'g/L', 'name' => 'g/L']);
            $this->ins('unit_conversions', ['company_id' => $cid, 'analyte_code' => 'HB', 'conventional_unit_id' => $conv, 'si_unit_id' => $si, 'factor' => 10, 'offset_value' => 0, 'si_decimals' => 0]);
            DB::table('results')->where('parameter_id', $this->splitCatalog($lab)['params']['hb'])->update(['unit_snapshot' => 'g/dL']);
        });
    }

    private function row(array $lab, $order, string $name): array
    {
        $sheet = $this->inLab($lab, fn () => app(ResultSheetService::class)->load($order, $lab['owner']));
        $rows = collect($sheet['departments'])->flatMap(fn ($d) => $d['sections'])->flatMap(fn ($s) => $s['rows']);

        return ['row' => $rows->firstWhere('name', $name), 'system' => $sheet['unit_system']];
    }

    public function test_a_row_with_a_stored_factor_exposes_both_systems_and_the_company_choice(): void
    {
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['radiology' => null, 'chemistry' => null, 'hb' => '12.5']);
        $this->convertHb($this->lab);

        ['row' => $row, 'system' => $system] = $this->row($this->lab, $x['order'], 'Hemoglobin (Hb)');
        $u = $row['units'];
        $this->assertSame('conventional', $system);
        $this->assertTrue($u['convertible']);
        $this->assertSame('g/dL', $u['conventional']['unit']);
        $this->assertEqualsWithDelta(12.5, $u['conventional']['value'], 0.0001);
        $this->assertSame('g/L', $u['si']['unit']);
        $this->assertEqualsWithDelta(125.0, $u['si']['value'], 0.0001);
        $this->assertEqualsWithDelta(120.0, $u['si']['low'], 0.0001);
        $this->assertEqualsWithDelta(150.0, $u['si']['high'], 0.0001);
        $this->assertSame($u['conventional'], $u['display'], 'a conventional-system company displays the stored side');

        $this->asSystem(fn () => DB::table('companies')->where('id', $this->lab['company']->id)->update(['unit_system' => 'si']));
        ['row' => $row, 'system' => $system] = $this->row($this->lab, $x['order'], 'Hemoglobin (Hb)');
        $this->assertSame('si', $system);
        $this->assertSame($row['units']['si'], $row['units']['display']);
        $this->assertSame('g/dL', $row['unit'], 'the existing unit field is unchanged');
        $this->assertEquals(12.5, DB::table('results')->where('parameter_id', $this->splitCatalog($this->lab)['params']['hb'])->value('value_numeric'), 'stored value untouched');
    }

    public function test_a_row_without_a_factor_is_not_convertible_and_conversions_do_not_cross_companies(): void
    {
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['radiology' => null, 'chemistry' => null]);
        $this->convertHb($this->lab);
        $this->asSystem(fn () => DB::table('companies')->where('id', $this->lab['company']->id)->update(['unit_system' => 'si']));

        ['row' => $plt] = $this->row($this->lab, $x['order'], 'Platelet count');
        $this->assertFalse($plt['units']['convertible']);
        $this->assertNull($plt['units']['si']);
        $this->assertSame('thou/cumm', $plt['units']['display']['unit']);

        // another company with the same analyte code and no factors of its own never inherits company A's
        $b = $this->createLab('Units Lab B');
        $y = $this->visit($b, $this->patientFor($b), ['radiology' => null, 'chemistry' => null]);
        $this->asSystem(fn () => DB::table('companies')->where('id', $b['company']->id)->update(['unit_system' => 'si']));
        ['row' => $hb] = $this->row($b, $y['order'], 'Hemoglobin (Hb)');
        $this->assertFalse($hb['units']['convertible']);
        $this->assertSame('g/dL', $hb['units']['display']['unit']);
    }
}
