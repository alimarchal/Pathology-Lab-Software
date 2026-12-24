<?php

namespace Tests\Feature\Reports;

use App\Models\Ai\AiAnalysis;
use App\Models\Result\Result;
use App\Services\Ai\AiAnalysisService;
use App\Services\Ai\AiSettings;
use App\Services\Reports\Pdf\NastaliqText;
use App\Services\Reports\Pdf\Text;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportLifecycleService;
use App\Services\Reports\ReportRenderer;
use App\Services\Reports\SampleReports;
use App\Support\Ai\AiWarning;
use App\Support\Fonts\UrduFonts;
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

    public function test_every_page_has_the_same_letterhead_and_footer_and_only_page_one_the_patient_and_the_qr(): void
    {
        $r = $this->render('long');
        $this->assertGreaterThanOrEqual(2, $r['pages']);
        $this->assertSame(1, substr_count($r['text'], 'Scan to verify / view online'), 'one QR, on page 1');
        $this->assertSame($r['pages'], substr_count($r['text'], '051-1234567'), 'the letterhead is on every page');
        $this->assertSame(1, substr_count($r['text'], 'Ayesha Khan'), 'the patient details are printed once');
        $this->assertSame($r['pages'], substr_count($r['text'], 'Results relate only to the sample received'), 'the footer is on every page');
        $this->assertStringNotContainsString('scan the QR code', $r['text'], 'the footer no longer carries the QR text');
        $this->assertStringContainsString('Page 1 of '.$r['pages'], $r['text']);

        foreach (['full', 'compact', 'blank_preprinted'] as $mode) {
            $m = $this->render('cbc', ['letterhead_mode' => $mode, 'reserved_top_mm' => 40, 'reserved_bottom_mm' => 25]);
            $this->assertSame(1, substr_count($m['text'], 'Scan to verify / view online'), $mode);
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
    /** The values of an Urdu sentence print in the order they were written: "Hb 9.2، 10.8" must never become "10.8 ... 9.2 Hb". */
    public function test_numbers_inside_an_urdu_sentence_keep_their_order(): void
    {
        $r = $this->render('cbc', [], function ($d) {
            $d = SampleReports::withAi($d);
            $d['ai']['text']['ur'] = 'HB 9.2، 10.8، اب 12.3 g/dL ہے، یعنی مسلسل بہتری۔';

            return $d;
        });

        $this->assertMatchesRegularExpression('/HB 9\.2.{0,12}10\.8/su', $r['text']);
        $this->assertSame('<span class="ur">اب</span> 12.3'."\u{00A0}".'g/dL <span class="ur">ہے،</span> &lt;b&gt;', Text::urdu('اب 12.3 g/dL ہے، <b>'));
    }

    public function test_the_ai_block_is_short_bilingual_last_and_names_only_the_confidence(): void
    {
        $with = $this->render('cbc', [], fn ($d) => SampleReports::withAi($d));
        $text = $with['text'];

        $this->assertStringContainsString('AI interpretation', $text);
        $this->assertStringContainsString('AI confidence for this report: 68%', $text);
        $this->assertStringContainsString('It is not a diagnosis', $text, 'the warning travels with it');
        $this->assertStringContainsString('show this report to a qualified doctor', (string) preg_replace('/\s+/', ' ', $text));
        $this->assertStringContainsString('Also consider', $text);
        $this->assertStringNotContainsString('Accepted by', $text);
        $this->assertStringNotContainsString('What could make this wrong', $text);

        $end = strpos($text, 'End of Report');
        $sig = strpos($text, 'Dr. Nadia Rauf');
        $ai = strpos($text, 'AI interpretation');
        $this->assertTrue($end < $sig && $sig < $ai, 'order: results, End of Report, signatures, AI block');
        $this->assertLessThanOrEqual(2, $with['pages']);

        $plain = $this->render('cbc');
        $this->assertStringNotContainsString('AI interpretation', $plain['text']);

        $english = $this->render('cbc', [], fn ($d) => SampleReports::withAi($d, urdu: false));
        $this->assertStringContainsString('AI interpretation', $english['text']);
    }

    /** One language takes the whole width, and a long text never stops the report (mPDF refuses very large HTML). */
    public function test_a_long_urdu_only_text_prints_with_the_city_line(): void
    {
        config(['reports.hb_view' => '']);
        NastaliqText::reset();
        $r = $this->render('cbc', ['urdu_font' => 'nastaliq'], function ($d) {
            $d = SampleReports::withAi($d);
            $d['ai']['languages'] = ['en' => false, 'ur' => true];
            $d['ai']['text']['ur'] = trim(str_repeat('جگر کا پروفائل اب نارمل ہے اور پہلے کی خرابی میں واضح بہتری آئی ہے۔ ', 25));
            $d['ai']['note'] = 'اب مظفرآباد میں پہلی بار: مصنوعی ذہانت بھی آپ کی میڈیکل رپورٹ کا جائزہ لیتی ہے۔';

            return $d;
        });
        config(['reports.hb_view' => 'off']);
        NastaliqText::reset();

        $this->assertGreaterThanOrEqual(1, $r['pages']);
        $this->assertStringNotContainsString('AI confidence for this report', $r['text'], 'no English column');
    }

    public function test_real_nastaliq_is_drawn_as_outlines_where_the_shaper_is_installed_and_never_blocks_a_report(): void
    {
        $lines = [['خلاصہ', 8.0, true], ['HB 9.2، 10.8، اب 12.3 g/dL (کم) ہے۔', 8.0, false]];
        NastaliqText::reset();
        $this->assertNull(NastaliqText::img($lines, 'nastaliq', 90), 'switched off: the caller prints the other face');

        config(['reports.hb_view' => '']);
        NastaliqText::reset();
        if (! NastaliqText::available()) {
            $this->markTestSkipped('HarfBuzz (hb-view) is not installed here.');
        }
        foreach (UrduFonts::PRINT_SHAPED as $font) {
            $img = (string) NastaliqText::img($lines, $font, 90);
            $svg = NastaliqText::$pictures[(string) preg_replace('/^.*var:([^"]+)".*$/s', '$1', $img)] ?? '';
            $this->assertStringContainsString('<path', $svg);
            $this->assertGreaterThan(5000, strlen($svg), $font);
        }
        $this->assertNull(NastaliqText::img($lines, 'amiri', 90), 'mPDF prints this one itself');
        config(['reports.hb_view' => 'off']);
        NastaliqText::reset();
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
        $this->assertStringNotContainsString('AI interpretation', $text($r1));

        // setting on + accepted + marked for print: printed at the very end, frozen into the report
        $this->asSystem(fn () => DB::table('settings')->where('company_id', $cid)->where('key', 'reports.print_ai_interpretation')->update(['value' => json_encode(true)]));
        $r2 = $this->inLab($lab, fn () => $svc()->finalizeAll($x['order'], $lab['owner'], ['amendment_reason' => 'AI added']))[0];
        $this->assertSame($a->id, $r2->ai_print['analysis_id']);
        $this->assertStringContainsString('AI interpretation', $text($r2));

        // a newer / different analysis cannot change a finalized report on re-render
        $this->asSystem(fn () => AiAnalysis::query()->withoutGlobalScopes()->whereKey($a->id)->update(['summary_en' => 'CHANGED LATER', 'reviewed_text' => 'CHANGED LATER']));
        $this->inLab($lab, fn () => $svc()->regenerate($r2->refresh()));
        $this->assertStringNotContainsString('CHANGED LATER', $text($r2));

        // not accepted (rejected / not marked for print): nothing printed even with the setting on
        $this->asSystem(fn () => DB::table('ai_analyses')->where('id', $a->id)->update(['printed_on_report' => false]));
        $r3 = $this->inLab($lab, fn () => $svc()->finalizeAll($x['order'], $lab['owner'], ['amendment_reason' => 'AI removed']))[0];
        $this->assertNull($r3->ai_print);
        $this->assertStringNotContainsString('AI interpretation', $text($r3));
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
        $this->assertStringNotContainsString('AI interpretation', $text());

        $a = $this->asSystem(fn () => AiAnalysis::factory()->done()->state(['company_id' => $lab['company']->id, 'branch_id' => $lab['branch']->id, 'order_id' => $x['order']->id, 'order_item_id' => $item,
            'review_decision' => 'accepted', 'reviewed_by' => $lab['owner']->id, 'reviewed_at' => now()])->create());
        $print = fn (bool $on) => $this->inLab($lab, fn () => app(AiAnalysisService::class)->setPrint($a->refresh(), $lab['owner'], $on));

        $print(true);
        $this->assertStringContainsString('AI interpretation', $text());
        $this->assertSame([1, 'final'], [$report->version, $report->status]);
        $this->assertStringNotContainsString('AMENDED', $text());
        $this->assertSame(1, DB::table('reports')->where('order_id', $x['order']->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->whereRaw("new_values->>'action' = ?", ['report_ai_added'])->count());

        // the lab's own wording of the advice; it can be changed, never emptied
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($lab['owner'])->putJson('/settings/report-extras', ['ai_warning' => ['en' => 'May be wrong. See Dr. Rauf for a diagnosis.', 'ur' => '']])->assertOk()->assertJsonPath('data.ai_warning.ur', AiWarning::UR);
        $this->inLab($lab, fn () => $svc()->regenerate($report->refresh()));
        $this->assertStringContainsString('See Dr. Rauf for a diagnosis', (string) preg_replace('/\s+/', ' ', $text()));
        $this->putJson('/settings/report-extras', ['ai_warning' => ['en' => '', 'ur' => '']])->assertOk()->assertJsonPath('data.ai_warning.en', AiWarning::EN);

        // one language on paper: the other column is gone (Settings > Report extras)
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($lab['owner'])->putJson('/settings/report-extras', ['ai_language' => 'en'])->assertOk()->assertJsonPath('data.ai_language', 'en');
        $doc = fn () => $this->inLab($lab, fn () => app(ReportEngine::class)->render($x['order'], ['report_id' => $report->id, 'ai' => $report->refresh()->ai_print]))['doc']['ai']['languages'];
        $this->assertSame(['en' => true, 'ur' => false], $doc());
        $this->putJson('/settings/report-extras', ['ai_language' => 'french'])->assertStatus(422);

        // this one report in Urdu and English while the lab's setting stays English
        $this->getJson("/reports/{$report->id}")->assertOk()->assertJsonPath('data.ai.language', 'en');
        $this->inLab($lab, fn () => app(AiAnalysisService::class)->setPrint($a->refresh(), $lab['owner'], true, 'both'));
        $this->assertSame('both', $report->refresh()->ai_print['print_language']);
        $this->assertSame(['en' => true, 'ur' => true], $doc());
        $this->getJson("/reports/{$report->id}")->assertJsonPath('data.ai.language', 'both');
        $this->getJson('/settings/report-extras')->assertJsonPath('ai_language', 'en');
        // also when the AI itself is set to one language: the choice on the report wins
        $this->inLab($lab, function () use ($a, $lab) {
            $settings = app(AiSettings::class);
            $settings->update(['language' => 'ur'], $lab['owner']);
            app(AiAnalysisService::class)->setPrint($a->refresh(), $lab['owner'], true, 'en');
            app(AiAnalysisService::class)->setPrint($a->refresh(), $lab['owner'], true, 'both');
            $settings->update(['language' => 'both'], $lab['owner']);
        });
        $this->assertSame(['en' => true, 'ur' => true], $doc());
        $this->putJson('/settings/report-extras', ['ai_language' => 'both'])->assertOk();

        $print(false);
        $this->assertStringNotContainsString('AI interpretation', $text());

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
