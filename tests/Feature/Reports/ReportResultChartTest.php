<?php

namespace Tests\Feature\Reports;

use App\Models\Party\Patient;
use App\Services\Reports\BrandingResolver;
use App\Services\Reports\Pdf\TrendChart;
use App\Services\Reports\ReportDataBuilder;
use App\Services\Reports\ReportDesigns;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportExtras;
use App\Services\Reports\ReportRenderer;
use App\Services\Reports\SampleReports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/** The line chart under a test with one to three numeric results (sugar, thyroid ...): earlier released values and today, only when it fits on the page. */
class ReportResultChartTest extends TestCase
{
    use BuildsReportFixtures, BuildsSplitFixtures, RefreshDatabase;

    private const TITLE = 'and today';

    private array $lab;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        Cache::flush();
        $this->lab = $this->createLab('Chart Lab');
        $this->patient = $this->patientFor($this->lab);
        $this->signatureProfile($this->lab, $this->lab['owner']);
    }

    /** @return array{pdf: string, pages: int, doc: array<string, mixed>} */
    private function report(string $mode = 'colour'): array
    {
        $x = $this->visit($this->lab, $this->patient, ['hb' => '12.5', 'radiology' => null]);

        return $this->inLab($this->lab, fn () => app(ReportEngine::class)->render($x['order']->fresh(), ['colour_mode' => $mode]));
    }

    private function history(): void
    {
        foreach (['9.0', '10.4'] as $i => $hb) {
            $this->releasedPriorVisit($this->lab, $this->patient, ['ordered_at' => now()->subDays(200 - $i * 60), 'hb' => $hb, 'plt' => '250', 'alt' => '30', 'radiology' => null]);
        }
    }

    /** @param  list<string>  $values  oldest first, 60 days apart */
    private function sugar(array $values, string $ref = '4 - 5.6'): array
    {
        $doc = SampleReports::make('lipid');
        $points = [];

        foreach ($values as $i => $v) {
            $at = now()->subDays((count($values) - 1 - $i) * 60);
            $points[] = ['value' => (float) $v, 'text' => $v, 'flag' => $v > 5.6 ? 'high' : 'normal', 'at' => $at->getTimestamp(), 'date' => $at->format('d-M-y')];
        }

        $row = ['name' => 'HbA1c (NGSP)', 'value' => end($values), 'ref' => $ref, 'unit' => '%', 'numeric' => (float) end($values), 'low' => 4.0, 'high' => 5.6] + $doc['sections'][0]['rows'][0];
        $doc['sections'] = [['layout' => 'lab', 'title' => 'HBA1C', 'department' => 'Biochemistry', 'sample_type' => 'Whole Blood', 'rows' => [$row], 'notes' => [], 'charts' => [['name' => 'HbA1c (NGSP)', 'unit' => '%', 'low' => 4.0, 'high' => 5.6, 'ref' => $ref, 'points' => $points]]]];

        return $doc;
    }

    public function test_the_chart_shows_the_earlier_released_values_and_today_and_keeps_the_report_on_one_page(): void
    {
        $this->history();
        $out = $this->report();
        $charts = array_merge(...array_column($out['doc']['sections'], 'charts'));

        $this->assertNotEmpty($charts);
        $hb = collect($charts)->first(fn ($c) => str_starts_with($c['name'], 'Hemoglobin'));
        $this->assertSame(['9.0', '10.4', '12.5'], array_column($hb['points'], 'text'), 'oldest first, today last');
        $text = $this->pdfText($out['pdf']);
        $this->assertStringContainsString(self::TITLE, $text);
        $this->assertStringContainsString($hb['points'][0]['date'], $text);
        $this->assertSame(1, $out['pages']);

        $mono = $this->report('mono');
        $this->assertStringContainsString(self::TITLE, $this->pdfText($mono['pdf']));
        $this->assertSame(1, $mono['pages']);
    }

    public function test_there_is_no_chart_on_a_first_visit_or_when_the_lab_switched_it_off(): void
    {
        $first = $this->report();
        $this->assertSame([], array_merge(...array_column($first['doc']['sections'], 'charts')));
        $this->assertStringNotContainsString(self::TITLE, $this->pdfText($first['pdf']));

        $this->actingAs($this->lab['owner'])->getJson('/settings/report-extras')->assertOk()->assertJsonPath('result_chart', true);
        $this->putJson('/settings/report-extras', ['result_chart' => 'maybe'])->assertStatus(422);
        $this->putJson('/settings/report-extras', ['result_chart' => false])->assertOk()->assertJsonPath('data.result_chart', false);
        $this->assertFalse(app(ReportExtras::class)->resolve($this->lab['company']->id, null)['result_chart']);

        // no earlier results on paper: no chart either, until the lab asks for it
        $id = $this->lab['company']->id;
        $extras = app(ReportExtras::class);
        $extras->put($id, null, 'result_chart', null);
        $extras->put($id, null, 'previous_results', 0);
        $this->assertFalse($extras->resolve($id, null)['result_chart']);
        $extras->put($id, null, 'result_chart', true);
        $this->assertTrue($extras->resolve($id, null)['result_chart']);
        $extras->put($id, null, 'result_chart', false);

        $this->history();
        app()->forgetInstance(ReportDataBuilder::class);
        $off = $this->report();
        $this->assertSame([], array_merge(...array_column($off['doc']['sections'], 'charts')));
        $this->assertStringNotContainsString(self::TITLE, $this->pdfText($off['pdf']));
    }

    public function test_every_template_has_room_for_it_also_with_ai_text_and_in_black_and_white(): void
    {
        $values = ['8.9', '8.1', '7.4', '7.7', '6.2', '5.5'];

        foreach (array_keys(ReportDesigns::ALL) as $id) {
            foreach ([false, true] as $mono) {
                $style = SampleReports::fullStyle(['design' => $id]);
                $out = app(ReportRenderer::class)->render(SampleReports::withAi($this->sugar($values)), $mono ? BrandingResolver::mono($style) : $style);
                $text = $this->pdfText($out['pdf']);

                $this->assertSame(1, $out['pages'], $id);
                $this->assertStringContainsString(self::TITLE, $text, $id);
                foreach ($values as $v) {
                    $this->assertStringContainsString($v, $text, $id);
                }
            }
        }
    }

    public function test_a_full_page_drops_the_chart_instead_of_starting_a_second_page(): void
    {
        $doc = SampleReports::make('cbc');
        $doc['sections'][] = $this->sugar(['8.9', '7.1', '5.5'])['sections'][0];
        $out = app(ReportRenderer::class)->render($doc, SampleReports::fullStyle());

        $this->assertSame(1, $out['pages']);
        $this->assertStringNotContainsString(self::TITLE, $this->pdfText($out['pdf']));
    }

    public function test_zones_come_from_the_labs_own_text_and_are_never_guessed(): void
    {
        $this->assertSame([
            ['label' => 'Normal', 'from' => null, 'to' => 5.7], ['label' => 'Prediabetes', 'from' => 5.7, 'to' => 6.4], ['label' => 'Diabetes', 'from' => 6.5, 'to' => null],
        ], TrendChart::bands("Normal: < 5.7 %\nPrediabetes: 5.7 - 6.4 %\nDiabetes: >= 6.5 %"));

        foreach (['4 - 5.6', '< 100', '', null, 'Assay/method specific: use the manufacturer insert', "Normal: < 5.7\nAsk your doctor"] as $text) {
            $this->assertSame([], TrendChart::bands($text));
        }

        $one = ['low' => null, 'high' => 100.0, 'points' => [['value' => 131.0, 'text' => '131', 'flag' => 'high', 'at' => 1000, 'date' => 'a'], ['value' => 90.0, 'text' => '90', 'flag' => 'normal', 'at' => 2000, 'date' => 'b']]];
        $svg = (string) TrendChart::large($one, 190, 40);
        $this->assertSame(1, substr_count($svg, 'stroke-dasharray'), 'only the limit that exists is drawn');
        $this->assertStringNotContainsString('>Low<', $svg);
        $this->assertNull(TrendChart::large(['points' => [$one['points'][0]]] + $one, 190, 40), 'one value is no trend');
    }
}
