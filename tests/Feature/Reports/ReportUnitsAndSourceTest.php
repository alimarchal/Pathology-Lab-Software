<?php

namespace Tests\Feature\Reports;

use App\Services\Reports\ReportDataBuilder;
use App\Services\Reports\ReportLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\Support\CountsQueries;
use Tests\TestCase;

/** Printed report: "Reference ranges: ..." footnote (per report group) and SI / conventional display units. */
class ReportUnitsAndSourceTest extends TestCase
{
    use BuildsReportFixtures, BuildsSplitFixtures, CountsQueries, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        Cache::flush();
        $this->lab = $this->createLab('Units Lab');
        $this->signatureProfile($this->lab, $this->lab['owner']);
    }

    private function withRangeSource(array $x, string $source = 'ifcc'): void
    {
        $cid = $this->lab['company']->id;
        $this->asSystem(function () use ($cid, $x, $source) {
            $hb = $this->splitCatalog($this->lab)['params']['hb'];
            $range = $this->ins('reference_ranges', ['company_id' => $cid, 'parameter_id' => $hb, 'sex' => 'any', 'low' => 12, 'high' => 15, 'source_type' => $source, 'source_year' => 2020]);
            DB::table('results')->where('order_item_id', $x['items']['cbc'])->where('parameter_id', $hb)->update(['reference_range_id' => $range]);
        });
    }

    private function text($report): string
    {
        $pdf = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($report));

        if (($dir = getenv('REPORT_SPLIT_PDF_DIR')) !== false && $dir !== '') {
            @mkdir($dir, 0777, true);
            file_put_contents($dir.'/source-'.preg_replace('/[^A-Za-z0-9]+/', '_', (string) $report->report_no).'.pdf', $pdf);
        }

        return $this->pdfText($pdf);
    }

    public function test_range_source_footnote_is_off_by_default_and_printed_per_group_when_enabled(): void
    {
        $this->setSplit($this->lab, 'by_department');
        $x = $this->visit($this->lab, $this->patientFor($this->lab));
        $this->withRangeSource($x);

        $reports = collect($this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($x['order'], $this->lab['owner'])))->keyBy('group_label');
        $this->assertStringNotContainsString('Reference ranges:', $this->text($reports['Hematology']));

        $this->asSystem(fn () => $this->ins('settings', ['company_id' => $this->lab['company']->id, 'group' => 'reports', 'key' => 'reports.show_range_source', 'value' => json_encode(true)]));
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->regenerate($reports['Hematology']->refresh()));
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->regenerate($reports['Chemistry']->refresh()));

        $this->assertStringContainsString('Reference ranges: IFCC 2020', $this->text($reports['Hematology']->refresh()));
        $this->assertStringNotContainsString('Reference ranges:', $this->text($reports['Chemistry']->refresh()), 'a group prints only the sources of its own results');
    }

    public function test_si_companies_see_converted_values_ranges_and_units_and_stored_data_is_untouched(): void
    {
        $cid = $this->lab['company']->id;
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['radiology' => null, 'chemistry' => null, 'hb' => '12.5']);
        $this->asSystem(function () use ($cid) {
            $conv = DB::table('units')->where('company_id', $cid)->where('code', 'g/dL')->value('id');
            $si = $this->ins('units', ['company_id' => $cid, 'code' => 'g/L', 'name' => 'g/L']);
            $this->ins('unit_conversions', ['company_id' => $cid, 'analyte_code' => 'HB', 'conventional_unit_id' => $conv, 'si_unit_id' => $si, 'factor' => 10, 'offset_value' => 0, 'si_decimals' => 0]);
            // results carry the unit text as a snapshot
            DB::table('results')->where('parameter_id', $this->splitCatalog($this->lab)['params']['hb'])->update(['unit_snapshot' => 'g/dL', 'ref_low' => 12, 'ref_high' => 15]);
        });

        $conventional = $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($x['order']));
        $row = collect($conventional['sections'][0]['rows'])->firstWhere('name', 'Hemoglobin (Hb)');
        $this->assertSame(['12.5', 'g/dL', '12 - 15'], [$row['value'], $row['unit'], $row['ref']]);

        $this->asSystem(fn () => DB::table('companies')->where('id', $cid)->update(['unit_system' => 'si']));
        $builder = app(ReportDataBuilder::class);
        $si = $this->inLab($this->lab, fn () => app()->make(ReportDataBuilder::class)->build($x['order']));
        $row = collect($si['sections'][0]['rows'])->firstWhere('name', 'Hemoglobin (Hb)');
        $this->assertSame(['125', 'g/L', '120 - 150'], [$row['value'], $row['unit'], $row['ref']]);
        $this->assertSame(125.0, $row['numeric']);
        $this->assertEquals(12.5, $this->asSystem(fn () => DB::table('results')->where('parameter_id', $this->splitCatalog($this->lab)['params']['hb'])->value('value_numeric')), 'stored result is unchanged');
        // platelets have no conversion row: shown as stored
        $plt = collect($si['sections'][0]['rows'])->firstWhere('name', 'Platelet count');
        $this->assertSame('thou/cumm', $plt['unit']);
        unset($builder);
    }

    public function test_the_conversion_and_the_footnote_cost_a_fixed_number_of_queries(): void
    {
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['radiology' => null]);
        $this->withRangeSource($x);
        $this->asSystem(fn () => DB::table('companies')->where('id', $this->lab['company']->id)->update(['unit_system' => 'si']));
        $n = $this->countQueries(fn () => $this->inLab($this->lab, fn () => app()->make(ReportDataBuilder::class)->build($x['order'])));
        $this->assertLessThanOrEqual(14, $n); // 12 + the analyzer-picture lookup
    }
}
