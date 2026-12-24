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
use Illuminate\Support\Str;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/** Printed range bar, trend page and smart page: all OFF by default (the report is byte-for-byte the old one) and each enabled on its own. */
class ReportExtrasPrintTest extends TestCase
{
    use BuildsReportFixtures, BuildsSplitFixtures, RefreshDatabase;

    private array $lab;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        Cache::flush();
        $this->lab = $this->createLab('Extras Lab');
        $this->patient = $this->patientFor($this->lab);
        $this->signatureProfile($this->lab, $this->lab['owner']);
        $this->splitCatalog($this->lab);
    }

    private function on(string ...$extras): void
    {
        foreach ($extras as $e) {
            app(ReportExtras::class)->put($this->lab['company']->id, null, $e, true);
        }
    }

    private function history(array $hbs): void
    {
        foreach ($hbs as $i => $hb) {
            $this->releasedPriorVisit($this->lab, $this->patient, ['ordered_at' => now()->subDays(200 - $i * 20), 'hb' => $hb, 'plt' => '250', 'alt' => '30', 'radiology' => null]);
        }
    }

    /** @return array{0: string, 1: array<string, mixed>} the PDF and the document array of a fresh visit */
    private function render(array $visit = []): array
    {
        $x = $this->visit($this->lab, $this->patient, $visit + ['hb' => '12.5', 'radiology' => null]);
        $report = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($x['order'], $this->lab['owner']))[0];
        $pdf = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($report));
        $doc = $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($x['order']->fresh()));

        return [$pdf, $doc];
    }

    public function test_earlier_results_are_on_and_every_other_extra_is_off_by_default(): void
    {
        $this->history(['9.0', '10.0']);
        [$pdf, $doc] = $this->render();

        $this->assertSame(['range_bar' => false, 'trend_chart' => false, 'smart_page' => false, 'previous_results' => 2, 'previous_graph' => true, 'result_chart' => true], $doc['meta']['extras']);
        $this->assertSame([], $doc['trends']);
        $this->assertNull($doc['smart']);
        $this->assertSame(1, $this->pdfPages($pdf));
        $this->assertStringNotContainsString('plain language', $this->pdfText($pdf));

        foreach ($doc['sections'] as $s) {
            foreach ($s['rows'] as $r) {
                $this->assertEmpty($r['range_bar'] ?? null);
            }
        }
    }

    public function test_range_bar_only_for_numeric_values_with_a_range(): void
    {
        $this->on('range_bar');
        [, $doc] = $this->render();
        $bars = 0;

        foreach ($doc['sections'] as $s) {
            foreach ($s['rows'] as $r) {
                if (($r['type'] ?? '') !== 'param') {
                    continue;
                }

                if (! empty($r['range_bar'])) {
                    $bars++;
                    $this->assertNotNull($r['numeric']);
                    $this->assertTrue($r['low'] !== null || $r['high'] !== null);
                    $this->assertStringStartsWith('data:image/svg+xml;base64,', $r['range_bar']);
                }
            }
        }

        $this->assertGreaterThan(0, $bars);
    }

    public function test_trend_page_needs_numeric_history_and_prints_on_its_own_page(): void
    {
        $this->on('trend_chart');
        [$none, $docNone] = $this->render(); // no earlier results: nothing to chart, no page
        $this->assertSame([], $docNone['trends']);
        $this->assertSame(1, $this->pdfPages($none));

        $this->history(['9.0', '9.6', '10.4']);
        [$pdf, $doc] = $this->render(['hb' => '11.0']);
        $names = array_column($doc['trends'], 'name');

        $this->assertNotEmpty($doc['trends']);
        $this->assertSame(2, $this->pdfPages($pdf));
        $this->assertStringContainsString('Trends', $this->pdfText($pdf));
        $this->assertNotEmpty(array_filter($names, fn ($n) => preg_match('/h(a)?emoglobin|^hb/i', (string) $n)), 'names: '.implode(',', $names));
    }

    public function test_smart_page_lists_attention_in_plain_language_and_never_invents_body_data(): void
    {
        $this->on('smart_page');
        [$pdf, $doc] = $this->render(['hb' => '6.5']); // far below range

        $this->assertNotNull($doc['smart']);
        $this->assertNotEmpty($doc['smart']['attention']);
        $this->assertNull($doc['smart']['body'], 'no height/weight recorded: no BMI, nothing guessed');
        $this->assertSame(2, $this->pdfPages($pdf));
        $text = $this->pdfText($pdf);
        $this->assertStringContainsString('Your results in plain language', $text);
        $this->assertStringNotContainsString('BMI', $text);
    }

    public function test_smart_page_shows_bmi_when_height_and_weight_exist(): void
    {
        $this->on('smart_page');
        $this->asSystem(fn () => DB::table('patient_vitals')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $this->lab['company']->id, 'patient_id' => $this->patient->id,
            'height_cm' => 170, 'weight_kg' => 70, 'measured_at' => now()->subDays(2),
        ]));
        [, $doc] = $this->render();

        $this->assertSame(24.2, $doc['smart']['body']['bmi']);
        $this->assertSame('healthy', $doc['smart']['body']['category']);
    }
}
