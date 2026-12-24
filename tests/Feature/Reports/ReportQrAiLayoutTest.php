<?php

namespace Tests\Feature\Reports;

use App\Models\Ai\AiAnalysis;
use App\Models\Result\Result;
use App\Services\Ai\AiAnalysisService;
use App\Services\Reports\ReportLifecycleService;
use App\Services\Reports\ReportRenderer;
use App\Services\Reports\SampleReports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/** QR top-right of every page (no barcode on reports) and the AI interpretation block at the very end. */
class ReportQrAiLayoutTest extends TestCase
{
    use BuildsReportFixtures, BuildsSplitFixtures, RefreshDatabase;

    private function render(string $kind = 'cbc', array $style = [], ?callable $tweak = null): array
    {
        $doc = SampleReports::make($kind);
        $doc = $tweak ? $tweak($doc) : $doc;
        $out = app(ReportRenderer::class)->render($doc, SampleReports::style($style));

        return $out + ['text' => $this->pdfText($out['pdf'])];
    }

    public function test_the_qr_is_in_the_header_of_every_page_and_the_footer_and_patient_block_have_no_barcode(): void
    {
        $r = $this->render('long');
        $this->assertGreaterThanOrEqual(2, $r['pages']);
        $this->assertSame($r['pages'], substr_count($r['text'], 'Scan to verify / view online'), 'one QR caption per page');
        $this->assertStringNotContainsString('scan the QR code', $r['text'], 'the footer no longer carries the QR text');
        $this->assertStringContainsString('Page 1 of '.$r['pages'], $r['text']);

        foreach (['full', 'compact', 'blank_preprinted'] as $mode) {
            $m = $this->render('cbc', ['letterhead_mode' => $mode, 'reserved_top_mm' => 40, 'reserved_bottom_mm' => 25]);
            $this->assertSame($m['pages'], substr_count($m['text'], 'Scan to verify / view online'), $mode);
        }

        $this->assertStringNotContainsString('barcode', strtolower((string) file_get_contents(resource_path('views/reports/pdf/patient.blade.php'))));
        // sample labels keep theirs (analyzers read it)
        $this->assertStringContainsString('barcode', strtolower((string) file_get_contents(base_path('app/Services/Reports/Print/DocumentPrinter.php'))));
    }

    public function test_no_qr_without_a_verification_url_means_no_caption(): void
    {
        $r = $this->render('cbc', [], function (array $doc) {
            $doc['meta']['verify_url'] = null;

            return $doc;
        });
        $this->assertStringNotContainsString('Scan to verify', $r['text']);
    }

    /** Found by the report gallery: a real accepted analysis has multi-line notes mixing Urdu and Latin codes; the <br> inside an Urdu run made mPDF throw "Undefined array key 0" (HTTP 500 when the report was generated). */
    public function test_the_ai_block_prints_multi_line_notes_that_mix_urdu_and_latin_codes(): void
    {
        $r = $this->render('cbc', [], function ($d) {
            $d = SampleReports::withAi($d);
            $d['ai']['text']['ur'] = 'HB, RBC, HCT, MCV میں غیر معمولی اقدار نظر آتی ہیں؛ ان کا جائزہ ضروری ہے۔';
            $d['ai']['doctor_note'] = [
                'en' => "Key findings: HB low, MCV low.\nOverall confidence: Medium (66%).\nUrgency: soon.",
                'ur' => "اہم نتائج: HB (کم)، MCV (کم)۔\nمجموعی اعتماد: درمیانہ (66%)۔\nفوری ضرورت: جلد۔",
            ];

            return $d;
        });

        $this->assertStringContainsString('AI-generated interpretation', $r['text']);
        $this->assertStringContainsString('Overall confidence: Medium (66%).', str_replace("\n", ' ', $r['text']));
    }

    /** Found by the report gallery: "Accepted by ... on <time>" in the AI block was printed in UTC while the header and signature use the lab's zone. */
    public function test_the_ai_block_review_time_uses_the_labs_timezone(): void
    {
        $r = $this->render('cbc', [], function ($d) {
            $d = SampleReports::withAi($d);
            $d['ai']['reviewed_at'] = '2026-12-18T16:15:00+00:00';
            $d['ai']['timezone'] = 'Asia/Karachi';

            return $d;
        });

        $this->assertStringContainsString('on 18-Dec-2026 21:15', $r['text']);
    }

    public function test_the_ai_block_is_the_last_thing_on_the_report_bilingual_and_a4_fitting(): void
    {
        $with = $this->render('cbc', [], fn ($d) => SampleReports::withAi($d));
        $text = $with['text'];

        $this->assertStringContainsString('AI-generated interpretation', $text);
        $this->assertStringContainsString('AI-assisted analysis', $text, 'the fixed warning travels with it');
        $this->assertStringContainsString('Also consider', $text);
        $this->assertStringContainsString('What could make this wrong', $text);
        $this->assertStringContainsString('Confidence: Medium (68%)', $text);
        $this->assertStringContainsString('Accepted by: Dr. Farhan Ahmed', $text);

        $end = strpos($text, 'End of Report');
        $sig = strpos($text, 'Dr. Nadia Rauf');
        $ai = strpos($text, 'AI-generated interpretation');
        $this->assertTrue($end < $sig && $sig < $ai, 'order: results, End of Report, signatures, AI block');
        $this->assertLessThanOrEqual(2, $with['pages']);

        $plain = $this->render('cbc');
        $this->assertStringNotContainsString('AI-generated', $plain['text']);
        $this->assertGreaterThanOrEqual($plain['pages'], $with['pages']);

        $english = $this->render('cbc', [], fn ($d) => SampleReports::withAi($d, urdu: false));
        $this->assertStringContainsString('AI-generated interpretation', $english['text']);
    }

    public function test_the_ai_interpretation_prints_only_when_accepted_and_the_setting_is_on_and_is_frozen_in_the_report(): void
    {
        Storage::fake(config('lab.phi_disk', 'phi'));
        Cache::flush();
        $lab = $this->createLab('Ai Print Lab');
        $this->signatureProfile($lab, $lab['owner']);
        $x = $this->visit($lab, $this->patientFor($lab), ['radiology' => null]);
        $cid = $lab['company']->id;
        $svc = fn () => app(ReportLifecycleService::class);
        $text = fn ($r) => $this->pdfText($this->inLab($lab, fn () => $svc()->pdf($r->refresh())));

        $a = $this->asSystem(fn () => AiAnalysis::factory()->done()->state([
            'company_id' => $cid, 'branch_id' => $lab['branch']->id, 'order_id' => $x['order']->id, 'review_decision' => 'accepted', 'reviewed_by' => $lab['owner']->id,
            'reviewed_at' => now(), 'printed_on_report' => true,
        ])->create());

        // the lab switched it off explicitly: never printed (the default is on, following the doctor's accept + print switch)
        $this->asSystem(fn () => $this->ins('settings', ['company_id' => $cid, 'group' => 'reports', 'key' => 'reports.print_ai_interpretation', 'value' => json_encode(false)]));
        $r1 = $this->inLab($lab, fn () => $svc()->finalizeAll($x['order'], $lab['owner']))[0];
        $this->assertNull($r1->ai_print);
        $this->assertStringNotContainsString('AI-generated', $text($r1));

        // setting on + accepted + marked for print: printed at the very end, frozen into the report
        $this->asSystem(fn () => DB::table('settings')->where('company_id', $cid)->where('key', 'reports.print_ai_interpretation')->update(['value' => json_encode(true)]));
        $r2 = $this->inLab($lab, fn () => $svc()->finalizeAll($x['order'], $lab['owner'], ['amendment_reason' => 'AI added']))[0];
        $this->assertSame($a->id, $r2->ai_print['analysis_id']);
        $this->assertStringContainsString('AI-generated interpretation', $text($r2));

        // a newer / different analysis cannot change a finalized report on re-render
        $this->asSystem(fn () => AiAnalysis::query()->withoutGlobalScopes()->whereKey($a->id)->update(['summary_en' => 'CHANGED LATER', 'reviewed_text' => 'CHANGED LATER']));
        $this->inLab($lab, fn () => $svc()->regenerate($r2->refresh()));
        $this->assertStringNotContainsString('CHANGED LATER', $text($r2));

        // not accepted (rejected / not marked for print): nothing printed even with the setting on
        $this->asSystem(fn () => DB::table('ai_analyses')->where('id', $a->id)->update(['printed_on_report' => false]));
        $r3 = $this->inLab($lab, fn () => $svc()->finalizeAll($x['order'], $lab['owner'], ['amendment_reason' => 'AI removed']))[0];
        $this->assertNull($r3->ai_print);
        $this->assertStringNotContainsString('AI-generated', $text($r3));
    }

    public function test_switching_print_on_puts_the_text_into_the_issued_report_of_that_test_only_without_a_new_version(): void
    {
        Storage::fake(config('lab.phi_disk', 'phi'));
        Cache::flush();
        $lab = $this->createLab('Ai Later Lab');
        $x = $this->orderWithApprovedCbc($lab, $lab['owner']);
        $svc = fn () => app(ReportLifecycleService::class);
        $report = $this->inLab($lab, fn () => $svc()->finalize($x['order'], $lab['owner']));
        $item = DB::table('report_items')->where('report_id', $report->id)->value('order_item_id');
        $text = fn () => $this->pdfText($this->inLab($lab, fn () => $svc()->pdf($report->refresh())));
        $this->assertStringNotContainsString('AI-generated', $text());

        $a = $this->asSystem(fn () => AiAnalysis::factory()->done()->state(['company_id' => $lab['company']->id, 'branch_id' => $lab['branch']->id, 'order_id' => $x['order']->id, 'order_item_id' => $item,
            'review_decision' => 'accepted', 'reviewed_by' => $lab['owner']->id, 'reviewed_at' => now()])->create());
        $print = fn (bool $on) => $this->inLab($lab, fn () => app(AiAnalysisService::class)->setPrint($a->refresh(), $lab['owner'], $on));

        $print(true);
        $this->assertStringContainsString('AI-generated interpretation', $text());
        $this->assertSame([1, 'final'], [$report->version, $report->status]);
        $this->assertStringNotContainsString('AMENDED', $text());
        $this->assertSame(1, DB::table('reports')->where('order_id', $x['order']->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->whereRaw("new_values->>'action' = ?", ['report_ai_added'])->count());

        $print(false);
        $this->assertStringNotContainsString('AI-generated', $text());

        // a corrected value takes the old text off: it described another number
        $print(true);
        $this->asSystem(function () use ($item) {
            $r = Result::withoutGlobalScopes()->where('order_item_id', $item)->whereNotNull('value_numeric')->first();
            $r->value_numeric = (float) $r->value_numeric + 1;
            $r->syncChanges();
            event('eloquent.updated: '.Result::class, $r);
        });
        $this->assertFalse((bool) $a->refresh()->printed_on_report);
    }
}
