<?php

namespace Tests\Feature\Reports;

use App\Models\Party\Patient;
use App\Services\Reports\ReportDataBuilder;
use App\Services\Reports\ReportExtras;
use App\Services\Reports\ReportLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\Support\CountsQueries;
use Tests\TestCase;

/** The printed report: `show_trend` history column + sparkline, every split mode renders on A4. Set REPORT_SPLIT_PDF_DIR to keep the PDFs for eyeballing. */
class ReportTrendPrintTest extends TestCase
{
    use BuildsReportFixtures, BuildsSplitFixtures, CountsQueries, RefreshDatabase;

    private array $lab;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        Cache::flush();
        $this->lab = $this->createLab('Print Lab');
        $this->patient = $this->patientFor($this->lab);
        $this->signatureProfile($this->lab, $this->lab['owner']);
    }

    private function enableTrend(): void
    {
        $cat = $this->splitCatalog($this->lab);
        $this->asSystem(function () use ($cat) {
            $tpl = $this->ins('report_templates', ['company_id' => $this->lab['company']->id, 'name' => 'With trend', 'layout' => json_encode(['show_trend' => true])]);
            DB::table('tests')->whereIn('id', [$cat['tests']['cbc'], $cat['tests']['lft']])->update(['report_template_id' => $tpl]);
        });
    }

    /** @param  list<string>  $hbs oldest first, 10 days apart, released */
    private function history(array $hbs): void
    {
        foreach ($hbs as $i => $hb) {
            $this->releasedPriorVisit($this->lab, $this->patient, [
                'ordered_at' => now()->subDays(200 - $i * 20), 'hb' => $hb, 'plt' => (string) (200 + $i * 10), 'alt' => (string) (20 + $i * 5), 'radiology' => null,
            ]);
        }
    }

    private function keep(string $name, string $pdf): void
    {
        if (($dir = getenv('REPORT_SPLIT_PDF_DIR')) !== false && $dir !== '') {
            @mkdir($dir, 0777, true);
            file_put_contents($dir.'/'.$name.'.pdf', $pdf);
        }
    }

    private function pdfOf($report): string
    {
        return $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($report));
    }

    public function test_the_trend_column_shows_up_to_five_earlier_values_with_dates(): void
    {
        $this->enableTrend();
        $this->history(['9.0', '9.4', '10.1', '10.8', '11.2', '11.9']);
        $x = $this->visit($this->lab, $this->patient, ['hb' => '12.5', 'radiology' => null]);
        $report = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($x['order'], $this->lab['owner']))[0];

        $pdf = $this->pdfOf($report);
        $this->keep('combined-trend', $pdf);
        $text = $this->pdfText($pdf);

        $this->assertStringContainsString('Previous / Trend', $text);
        $this->assertStringContainsString('9.4 > 10.1 > 10.8 > 11.2 > 11.9', $text, 'the last five earlier values, oldest first');
        $this->assertStringNotContainsString('9.0 >', $text, 'the sixth-oldest value is not printed');
        $this->assertMatchesRegularExpression('/\d{2}-[A-Z][a-z]{2}-26 to \d{2}-[A-Z][a-z]{2}-26/', $text, 'first and last date of the earlier values');
        $this->assertSame(1, $this->pdfPages($pdf), 'A4: the trend column does not push a short report onto a second page');
        $this->assertStringContainsString('(A4)', (string) shell_exec('pdfinfo '.escapeshellarg($this->tmp($pdf))));
    }

    /** An analyzer or a unit change once reported Hb in g/L (or in a unit nobody defined): it must never stand beside g/dL as a bare number. */
    public function test_earlier_values_in_another_unit_are_converted_or_labelled_never_mixed(): void
    {
        $this->enableTrend();
        $this->history(['11.0', '120', '7.4']);
        $cid = $this->lab['company']->id;
        $this->asSystem(function () use ($cid) {
            $gdl = DB::table('units')->where('company_id', $cid)->where('code', 'g/dL')->value('id');
            $gl = $this->ins('units', ['company_id' => $cid, 'code' => 'g/L', 'name' => 'g/L']);
            $this->ins('unit_conversions', ['company_id' => $cid, 'analyte_code' => 'HB', 'conventional_unit_id' => $gdl, 'si_unit_id' => $gl, 'factor' => 10, 'offset_value' => 0]);
            DB::table('results')->where('company_id', $cid)->where('value_text', '120')->update(['unit_snapshot' => 'g/L']);
            DB::table('results')->where('company_id', $cid)->where('value_text', '7.4')->update(['unit_snapshot' => 'odd']);
        });
        $x = $this->visit($this->lab, $this->patient, ['hb' => '12.5', 'radiology' => null]);
        $previous = $this->asSystem(fn () => DB::table('results')->where('company_id', $cid)->where('value_text', '120')->value('id'));
        $this->asSystem(fn () => DB::table('results')->where('company_id', $cid)->where('value_text', '12.5')->update(['previous_result_id' => $previous]));

        $data = $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($x['order']));
        $row = $this->findRow($data, 'HB');

        $this->assertSame('12', $row['prev']['value'], '120 g/L is 12 g/dL');
        $this->assertSame([11.0, 12.0, null], array_map(fn ($h) => $h['numeric'] === null ? null : (float) $h['numeric'], $row['history']), 'the undefined unit is not plotted');
        $this->assertSame('7.4 odd', $row['history'][2]['value']);
    }

    /** @return array<string, mixed>|null the first parameter row with this code, wherever the section sits in the report data */
    private function findRow(mixed $data, string $code): ?array
    {
        if (! is_array($data)) {
            return null;
        }
        if (($data['type'] ?? null) === 'param' && mb_strtoupper((string) ($data['code'] ?? '')) === $code) {
            return $data;
        }
        foreach ($data as $v) {
            if (($hit = $this->findRow($v, $code)) !== null) {
                return $hit;
            }
        }

        return null;
    }

    /** Settings > Report extras: the default (last two visits and the graph), one visit, none. */
    public function test_the_last_two_visits_stand_beside_todays_result_and_the_lab_chooses_how_many(): void
    {
        $this->history(['9.1', '10.3', '11.4']);
        app(ReportExtras::class)->put($this->lab['company']->id, null, 'result_chart', false); // the line chart shows more visits than the columns (ReportResultChartTest)
        $x = $this->visit($this->lab, $this->patient, ['hb' => '12.5', 'radiology' => null]);
        $section = function () use ($x) {
            $doc = $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($x['order']));

            return collect($doc['sections'])->first(fn ($s) => $this->findRow($s['rows'], 'HB') !== null);
        };
        $values = fn (array $s) => array_map(fn ($h) => $h['value'] ?? null, $this->findRow($s['rows'], 'HB')['earlier'] ?? []);

        $two = $section();
        $this->assertSame(['10.3', '11.4'], $values($two), 'the last two visits, oldest first');
        $this->assertSame([now()->subDays(180)->setTimezone('Asia/Karachi')->format('d-M-y'), now()->subDays(160)->setTimezone('Asia/Karachi')->format('d-M-y')], $two['visits']);
        $this->assertNotNull($this->findRow($two['rows'], 'HB')['graph']);

        $report = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($x['order'], $this->lab['owner']))[0];
        $pdf = $this->pdfOf($report);
        $this->keep('previous-two', $pdf);
        $text = $this->pdfText($pdf);
        $this->assertMatchesRegularExpression('/12\.5.*10\.3\s+11\.4/', $text);
        $this->assertStringNotContainsString('9.1', $text);
        $this->assertSame(1, $this->pdfPages($pdf));

        $this->actingAs($this->lab['owner'])->putJson('/settings/report-extras', ['previous_results' => 1, 'previous_graph' => false])->assertOk()
            ->assertJsonPath('data.previous_results', 1)->assertJsonPath('data.previous_graph', false);
        $one = $section();
        $this->assertSame(['11.4'], $values($one));
        $this->assertNull($this->findRow($one['rows'], 'HB')['graph']);

        $this->putJson('/settings/report-extras', ['previous_results' => 0])->assertOk();
        $this->assertSame([], $section()['visits']);
        $this->putJson('/settings/report-extras', ['previous_results' => 3])->assertStatus(422);
    }

    public function test_a_first_visit_prints_no_empty_columns(): void
    {
        $x = $this->visit($this->lab, $this->patient, ['radiology' => null]);
        $doc = $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($x['order']));

        foreach ($doc['sections'] as $s) {
            $this->assertSame([], $s['visits'] ?? []);
        }
    }

    public function test_when_switched_off_the_report_has_no_history_column_and_no_history_query(): void
    {
        $this->inLab($this->lab, fn () => app(ReportExtras::class)->put($this->lab['company']->id, null, 'previous_results', 0));
        $this->history(['9.0', '10.0']);
        $x = $this->visit($this->lab, $this->patient, ['radiology' => null]);

        $queries = $this->recordQueries(fn () => $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($x['order'])));
        $this->assertSame([], array_values(array_filter($queries, fn ($q) => str_contains($q, 'row_number()'))));

        $report = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($x['order'], $this->lab['owner']))[0];
        $this->assertStringNotContainsString('Previous / Trend', $this->pdfText($this->pdfOf($report)));
    }

    public function test_a_printed_trend_never_shows_unreleased_values_or_newer_visits_and_is_stable_on_reprint(): void
    {
        $this->enableTrend();
        $this->history(['10.0', '11.0']);
        // an older visit that is approved but whose report is held (unpaid) must not leak onto a later report
        $held = $this->visit($this->lab, $this->patient, ['ordered_at' => now()->subDays(100), 'hb' => '8.8', 'radiology' => null]);
        $this->invoiceFor($this->lab, $held['order'], 700);
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($held['order'], $this->lab['owner']));

        $x = $this->visit($this->lab, $this->patient, ['ordered_at' => now()->subDays(1), 'hb' => '12.0', 'radiology' => null]);
        $report = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($x['order'], $this->lab['owner']))[0];
        $text = $this->pdfText($this->pdfOf($report));
        $this->assertStringNotContainsString('8.8', $text);
        $this->assertStringContainsString('10 > 11', preg_replace('/10\.0 > 11\.0/', '10 > 11', $text));

        // a newer visit arrives later; re-rendering the old report must not change what it shows
        $newer = $this->visit($this->lab, $this->patient, ['ordered_at' => now()->addMinute(), 'hb' => '15.5', 'radiology' => null]);
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($newer['order'], $this->lab['owner']));
        $again = $this->pdfText($this->inLab($this->lab, fn () => (function () use ($report) {
            app(ReportLifecycleService::class)->regenerate($report->refresh());

            return app(ReportLifecycleService::class)->pdf($report->refresh());
        })()));
        $this->assertStringNotContainsString('15.5', $again);
    }

    public function test_the_history_costs_one_query_whatever_the_number_of_parameters_or_visits(): void
    {
        $this->enableTrend();
        $x = $this->visit($this->lab, $this->patient, ['radiology' => null, 'order_no' => 'ORD-26-BUDGET']);
        $few = $this->recordQueries(fn () => $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($x['order'])));

        $this->history(['9.0', '9.5', '10.0', '10.5', '11.0', '11.5']);
        $many = $this->recordQueries(fn () => $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($x['order'])));

        $this->assertCount(count($few), $many, 'six prior visits cost no extra query');
        $this->assertLessThanOrEqual(12, count($many)); // 10 + the analyzer-picture lookup (2 queries, only for lab lines)
        $this->assertCount(1, array_filter($many, fn ($q) => str_contains($q, 'row_number()')));
    }

    public function test_every_split_mode_renders_a_valid_a4_pdf_per_report(): void
    {
        $this->enableTrend();
        $this->history(['10.0', '10.6', '11.2']);

        foreach (['combined' => 2, 'by_department' => 3, 'per_test' => 3] as $mode => $expected) {
            $this->setSplit($this->lab, $mode);
            $x = $this->visit($this->lab, $this->patient, ['hb' => '11.8']);
            $reports = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($x['order'], $this->lab['owner']));
            $this->assertCount($expected, $reports, $mode);

            foreach ($reports as $r) {
                $pdf = $this->pdfOf($r);
                $this->assertStringStartsWith('%PDF', $pdf);
                $this->assertGreaterThanOrEqual(1, $this->pdfPages($pdf));
                $this->assertStringContainsString($r->report_no, $this->pdfText($pdf));
                $this->keep($mode.'-'.preg_replace('/[^A-Za-z0-9]+/', '_', $r->group_label ?: 'all'), $pdf);
            }
        }
    }

    private function tmp(string $pdf): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rpt').'.pdf';
        file_put_contents($path, $pdf);

        return $path;
    }
}
