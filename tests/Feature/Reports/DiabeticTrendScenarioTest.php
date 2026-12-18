<?php

namespace Tests\Feature\Reports;

use App\Models\Party\Patient;
use App\Services\Reports\ReportDataBuilder;
use App\Services\Reports\ReportExtras;
use App\Services\Reports\ReportLifecycleService;
use App\Services\Results\ResultHistoryService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/**
 * Scenario: a diabetic patient with six HbA1c and glucose results over two years, recorded in mixed units (two HbA1c in mmol/mol, two glucose in
 * mmol/L). Trend data must come out in ONE unit with the converted points marked; an unconvertible unit is left out, never plotted.
 */
class DiabeticTrendScenarioTest extends TestCase
{
    use BuildsReportFixtures, BuildsSplitFixtures, RefreshDatabase;

    private array $lab;

    private Patient $patient;

    private string $a1c;

    private string $glu;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        Cache::flush();
        $this->lab = $this->createLab('Diabetes Lab');
        $this->signatureProfile($this->lab, $this->lab['owner']);
        $this->patient = $this->patientFor($this->lab, ['name' => 'Hamid Raza', 'sex' => 'male', 'dob' => '1968-03-02']);
        $cid = $this->lab['company']->id;
        $cat = $this->splitCatalog($this->lab);

        [$this->a1c, $this->glu] = $this->asSystem(function () use ($cid, $cat) {
            $u = fn (string $c) => DB::table('units')->where('company_id', $cid)->where('code', $c)->value('id') ?? $this->ins('units', ['company_id' => $cid, 'code' => $c, 'name' => $c]);
            $p = fn (string $code, string $name, string $unit) => $this->ins('test_parameters', ['company_id' => $cid, 'test_id' => $cat['tests']['lft'], 'kind' => 'parameter', 'code' => $code, 'name' => $name, 'result_type' => 'numeric', 'decimals' => 1, 'sort_order' => 5, 'unit_id' => $u($unit)]);
            $this->ins('unit_conversions', ['company_id' => $cid, 'analyte_code' => 'HBA1C', 'conventional_unit_id' => $u('%'), 'si_unit_id' => $u('mmol/mol'), 'factor' => 10.929, 'offset_value' => -23.5, 'si_decimals' => 0]);
            $this->ins('unit_conversions', ['company_id' => $cid, 'analyte_code' => 'GLU', 'conventional_unit_id' => $u('mg/dL'), 'si_unit_id' => $u('mmol/L'), 'factor' => 0.0555, 'offset_value' => 0, 'si_decimals' => 1]);

            return [$p('HBA1C', 'HbA1c', '%'), $p('GLU', 'Glucose (random)', 'mg/dL')];
        });
    }

    /** One visit with an approved HbA1c and glucose, each in the given unit, then released. */
    private function diabeticVisit(int $daysAgo, array $a1c, array $glu, bool $release = true): array
    {
        $x = $this->visit($this->lab, $this->patient, ['haematology' => null, 'chemistry' => null, 'radiology' => null, 'ordered_at' => now()->subDays($daysAgo)]);
        $cid = $this->lab['company']->id;
        $this->asSystem(function () use ($x, $cid, $a1c, $glu, $daysAgo) {
            $item = $this->ins('order_items', ['company_id' => $cid, 'order_id' => $x['order']->id, 'item_type' => 'test', 'test_id' => $this->splitCatalog($this->lab)['tests']['lft'], 'list_price' => 900, 'status' => 'approved']);
            $at = now()->subDays($daysAgo)->addMinutes(20);

            foreach ([[$this->a1c, $a1c, 4.0, 5.6], [$this->glu, $glu, 70.0, 140.0]] as [$param, [$value, $unit], $lo, $hi]) {
                // the printed range follows the unit the value was stored in
                [$rl, $rh] = $unit === 'mmol/mol' ? [20.0, 38.0] : ($unit === 'mmol/L' ? [3.9, 7.8] : [$lo, $hi]);
                $flag = $value < $rl ? 'low' : ($value > $rh ? 'high' : 'normal');
                $this->ins('results', [
                    'company_id' => $cid, 'order_item_id' => $item, 'parameter_id' => $param, 'value_text' => (string) $value, 'value_numeric' => $value, 'unit_snapshot' => $unit, 'flag' => $flag,
                    'ref_low' => $rl, 'ref_high' => $rh, 'status' => 'approved', 'entered_by' => $this->lab['owner']->id, 'entered_at' => $at,
                    'verified_by' => $this->lab['owner']->id, 'verified_at' => $at, 'approved_by' => $this->lab['owner']->id, 'approved_at' => $at,
                ]);
            }
        });

        if ($release) {
            $x['report'] = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($x['order'], $this->lab['owner']))[0];
        }

        return $x;
    }

    private function sixVisits(): array
    {
        // oldest -> newest. 8.8% = 73 mmol/mol, 7.6% = 60 mmol/mol; 162 mg/dL = 9.0 mmol/L
        $this->diabeticVisit(700, [9.4, '%'], [210, 'mg/dL']);
        $this->diabeticVisit(540, [73, 'mmol/mol'], [9.9, 'mmol/L']);
        $this->diabeticVisit(380, [8.1, '%'], [176, 'mg/dL']);
        $this->diabeticVisit(220, [60, 'mmol/mol'], [8.2, 'mmol/L']);
        $this->diabeticVisit(90, [7.1, '%'], [150, 'mg/dL']);

        return $this->diabeticVisit(1, [6.8, '%'], [128, 'mg/dL']);
    }

    private function guest(): static
    {
        $this->flushSession();
        Auth::forgetGuards();
        app()->forgetInstance(CurrentTenant::class);

        return $this;
    }

    private function series(string $param, bool $released = false): array
    {
        return $this->inLab($this->lab, fn () => app(ResultHistoryService::class)->series($this->lab['company']->id, $this->patient->id, $param, 20, $released));
    }

    public function test_mixed_units_are_converted_into_the_unit_of_the_newest_result(): void
    {
        $this->sixVisits();
        $s = $this->series($this->a1c);

        $this->assertCount(6, $s['points']);
        $this->assertSame('%', $s['parameter']['unit']);
        $this->assertSame(2, $s['converted']);
        $this->assertSame(0, $s['excluded']);
        $this->assertEqualsWithDelta([9.4, 8.8, 8.1, 7.6, 7.1, 6.8], array_column($s['points'], 'numeric'), 0.06, 'oldest to newest, one unit');
        $this->assertSame(['%'], array_values(array_unique(array_column($s['points'], 'unit'))));
        $this->assertSame(['low' => 4.0, 'high' => 5.6], $s['reference'], 'the range of the newest result, in its unit');

        $g = $this->series($this->glu);
        $this->assertSame('mg/dL', $g['parameter']['unit']);
        $this->assertEqualsWithDelta([210, 178.4, 176, 147.7, 150, 128], array_column($g['points'], 'numeric'), 1.2);
    }

    public function test_an_unconvertible_unit_is_left_out_not_plotted(): void
    {
        $this->sixVisits();
        $this->diabeticVisit(60, [55.0, 'IU/odd'], [100, 'mg/dL']);
        $s = $this->series($this->a1c);

        $this->assertSame(1, $s['excluded']);
        $this->assertNotContains(55.0, array_column($s['points'], 'numeric'));
        $this->assertCount(6, $s['points']);
    }

    public function test_staff_history_endpoint_returns_the_converted_series_and_is_company_scoped(): void
    {
        $this->sixVisits();
        $this->actingAs($this->lab['owner'])->getJson("/patients/{$this->patient->id}/result-history/{$this->a1c}")->assertOk()
            ->assertJsonPath('data.converted', 2)->assertJsonPath('data.parameter.unit', '%');
        $list = $this->actingAs($this->lab['owner'])->getJson("/patients/{$this->patient->id}/result-history")->assertOk()->json('data');
        $this->assertContains($this->a1c, array_column($list, 'id'));

        $other = $this->createLab('Rival Lab');
        $this->guest()->actingAs($other['owner'])->getJson("/patients/{$this->patient->id}/result-history/{$this->a1c}")->assertNotFound();
    }

    public function test_the_printed_trend_page_has_the_chart_the_unit_note_and_flag_colours(): void
    {
        app(ReportExtras::class)->put($this->lab['company']->id, null, 'trend_chart', true);
        app(ReportExtras::class)->put($this->lab['company']->id, null, 'range_bar', true);
        $x = $this->sixVisits();
        $doc = $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($x['order']->fresh()));
        $byName = collect($doc['trends'])->keyBy('name');

        $this->assertTrue($byName->has('HbA1c'));
        $this->assertCount(5 + 1, $byName['HbA1c']['points'], 'five earlier values (the history limit) plus this report');
        $this->assertSame('%', $byName['HbA1c']['unit']);
        $this->assertStringStartsWith('data:image/svg+xml', $byName['HbA1c']['chart']);

        $pdf = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($x['report']));
        $this->assertSame(2, $this->pdfPages($pdf), 'result page plus the trend page, A4');
        $this->assertStringContainsString('Trends', $this->pdfText($pdf));
    }

    public function test_a_patient_without_history_gets_no_trend_page_and_a_smart_page_without_inventions(): void
    {
        app(ReportExtras::class)->put($this->lab['company']->id, null, 'trend_chart', true);
        app(ReportExtras::class)->put($this->lab['company']->id, null, 'smart_page', true);
        $x = $this->diabeticVisit(1, [9.8, '%'], [260, 'mg/dL']);
        $doc = $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($x['order']->fresh()));

        $this->assertSame([], $doc['trends']);
        $this->assertNull($doc['smart']['body'], 'no height / weight on file: no BMI, no BMR');
        $names = array_column($doc['smart']['attention'], 'name');
        $this->assertContains('HbA1c', $names);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) collect($doc['smart']['attention'])->firstWhere('name', 'HbA1c')['meaning_ur'], 'the Urdu explanation is present');
        $this->assertArrayNotHasKey('ai', $doc['smart'], 'AI output is never part of the plain-language page');
    }

    public function test_the_urdu_smart_page_renders_to_a_valid_pdf(): void
    {
        app(ReportExtras::class)->put($this->lab['company']->id, null, 'smart_page', true);
        $this->asSystem(fn () => DB::table('patient_vitals')->insert(['id' => (string) Str::uuid7(), 'company_id' => $this->lab['company']->id, 'patient_id' => $this->patient->id, 'height_cm' => 172, 'weight_kg' => 88, 'measured_at' => now()->subDays(3)]));
        $x = $this->diabeticVisit(1, [9.8, '%'], [260, 'mg/dL']);
        $pdf = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($x['report']));

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertSame(2, $this->pdfPages($pdf));
        $text = $this->pdfText($pdf);
        $this->assertStringContainsString('Your results in plain language', $text);
        $this->assertStringContainsString('BMI', $text);
        $this->assertStringContainsString('29.7', $text, '88 kg at 172 cm');
    }

    public function test_a_range_bar_is_printed_only_for_ranged_numbers(): void
    {
        app(ReportExtras::class)->put($this->lab['company']->id, null, 'range_bar', true);
        $x = $this->diabeticVisit(1, [9.8, '%'], [260, 'mg/dL']);
        $doc = $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($x['order']->fresh()));
        $rows = collect($doc['sections'])->flatMap(fn ($s) => $s['rows'])->where('type', 'param');

        $this->assertTrue($rows->every(fn ($r) => ($r['range_bar'] === null) === ($r['numeric'] === null || ($r['low'] === null && $r['high'] === null))));
        $this->assertGreaterThan(0, $rows->whereNotNull('range_bar')->count());
    }
}
