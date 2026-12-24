<?php

namespace Tests\Feature\Ai;

use App\Jobs\Ai\RunAiAnalysisJob;
use App\Models\Ai\AiAnalysis;
use App\Models\Ai\AiAnalysisFinding;
use App\Models\Ai\AiAnalysisRun;
use App\Services\Ai\AiAnalysisRunner;
use App\Services\Ai\AiSettings;
use App\Support\Ai\AiWarning;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\BuildsAiFixtures;
use Tests\TestCase;

/** End to end through the HTTP API: request -> queue (sync in tests) -> ensemble -> consolidate -> findings -> review. */
class AiAnalysisFlowTest extends TestCase
{
    use BuildsAiFixtures, RefreshDatabase;

    private array $lab;

    private array $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootAi();
        $this->order = $this->aiOrder($this->lab);
        $this->seedFerritinTest($this->lab);
    }

    private function request(?string $who = 'path', array $body = [])
    {
        return $this->ai($this->lab, $who)->postJson(route('ai.orders.analyses.store', $this->order['order']->id), $body);
    }

    public function test_an_ensemble_analysis_is_stored_with_findings_confidence_and_bilingual_text(): void
    {
        $this->fakeEnsemble();
        $res = $this->request()->assertStatus(202)->assertJsonPath('data.created', true);

        $a = $res->json('data.analysis');
        $this->assertSame('done', $a['status']);
        $this->assertSame('high', $a['confidence']['label']);
        $this->assertFalse($a['confidence']['models_disagree']);
        $this->assertSame('ok', $a['urdu']['status']);
        $this->assertStringContainsString('microcytic', $a['summary']['en']);
        $this->assertStringContainsString('Hb', $a['summary']['ur']);
        $this->assertSame(['en' => AiWarning::PENDING_EN, 'ur' => AiWarning::PENDING_UR], $a['label']);
        $this->assertTrue($a['pending_review']);

        $this->assertCount(2, $a['findings']);
        $hb = collect($a['findings'])->firstWhere('parameter_code', 'HB');
        $this->assertSame([2, 2], [$hb['agreement']['models_agreeing'], $hb['agreement']['models_total']]);
        $this->assertSame('agrees', $hb['rule_check']);
        $this->assertNotEmpty($hb['confidence']['why']);
        $this->assertNotNull($hb['parameter_id'], 'mapped to our catalogue parameter');

        // doctor note: 3-5 lines, engine composed, both languages
        $this->assertGreaterThanOrEqual(3, count(explode("\n", $a['doctor_note']['en'])));
        $this->assertLessThanOrEqual(5, count(explode("\n", $a['doctor_note']['ur'])));
        $this->assertStringContainsString('Overall confidence: High', $a['doctor_note']['en']);
        $this->assertStringContainsString('مجموعی اعتماد', $a['doctor_note']['ur']);

        // also-consider + could-be-wrong are never empty
        $this->assertNotEmpty($a['also_consider']);
        $this->assertNotEmpty($a['could_be_wrong']);

        // follow-up: FERRITIN exists in the catalogue, NOSUCHTEST is dropped
        $this->assertSame(['FERRITIN'], array_column($a['followup_tests'], 'code'));
        $this->assertSame(1, $a['confidence_breakdown']['dropped_followup_codes']);
        $this->assertSame(['FERRITIN'], $hb['followup_codes']);

        $this->assertSame(2, $this->asSystem(fn () => AiAnalysisRun::withoutGlobalScopes()->where('parsed_ok', true)->count()));
        $this->assertSame(2, $a['usage']['tokens_in'] > 0 ? 2 : 0);
        $this->assertGreaterThan(0, $a['usage']['cost_estimate']);
    }

    public function test_results_flags_and_statuses_are_never_changed(): void
    {
        $before = $this->checksum();
        // the model "wrongly" claims things; nothing may leak back into results
        $this->fakeEnsemble($this->answer(['findings' => [['parameter_code' => 'GLU', 'direction' => 'high', 'value' => '92', 'finding' => ['en' => 'x', 'ur' => 'GLU زیادہ ہے بالکل زیادہ'], 'cluster' => 'dysglycaemia', 'urgency' => 'routine', 'certainty' => 0.9]]]));
        $this->request()->assertStatus(202);

        $this->assertSame($before, $this->checksum());
        $this->assertSame('normal', $this->asSystem(fn () => DB::table('results')->where('id', $this->order['results']['glu'])->value('flag')));
    }

    public function test_no_identifier_ever_reaches_a_provider(): void
    {
        $this->fakeEnsemble();
        $this->request()->assertStatus(202);

        $sent = $this->sentBodies();
        $this->assertNotSame('', $sent);

        foreach (['zubair', 'khanzada', 'ahmed', '35202', '1234567', '0300', '1112223', 'mrn-2026', '004455', 'ord-20269911', '20269911', 'rashid', 'mahmood', 'gulberg', 'lahore', 'house 12'] as $needle) {
            $this->assertStringNotContainsString($needle, $sent, "'{$needle}' reached a provider");
        }

        // what was sent: age band + sex + scrubbed note + results
        $this->assertStringContainsString('30-39 years', $sent);
        $this->assertStringContainsString('fatigue for 2 months', $sent);
        $this->assertStringContainsString('"flag":"low"', Http::recorded()->first()[0]->data()['messages'][0]['content']);
        $this->assertStringContainsString('decision-support assistant', $sent);

        // the stored audit copy is encrypted at rest and equally clean
        $this->assertStringNotContainsStringIgnoringCase('zubair', json_encode($this->theAnalysis()->payload));
        $this->assertNotSame(json_encode($this->theAnalysis()->payload), DB::table('ai_analyses')->value('payload'));
        $this->assertStringNotContainsString('Fatigue', (string) DB::table('ai_analyses')->value('payload'));
    }

    public function test_one_failing_provider_does_not_stop_the_ensemble(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response(['error' => ['message' => 'overloaded']], 529),
            'api.openai.com/*' => Http::response($this->openaiReply($this->answer()), 200),
        ]);

        $a = $this->request()->assertStatus(202)->json('data.analysis');

        $this->assertSame('done', $a['status']);
        $this->assertTrue($a['confidence']['score'] > 0);
        $runs = collect($a['runs']);
        $this->assertCount(2, $runs);
        $this->assertFalse($runs->firstWhere('provider', 'anthropic')['parsed_ok']);
        $this->assertStringContainsString('HTTP 529', $runs->firstWhere('provider', 'anthropic')['error']);
        $this->assertTrue($runs->firstWhere('provider', 'openai')['parsed_ok']);
        // only one model answered: no cross-model agreement, so never High
        $this->assertNotSame('high', $a['confidence']['label']);
        $this->assertTrue($a['confidence_breakdown']['single_model']);
    }

    public function test_all_providers_failing_marks_the_analysis_failed_and_allows_a_retry(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::sequence()->push('down', 503)->push('down', 503)->push('down', 503)->push($this->anthropicReply($this->answer()), 200),
            'api.openai.com/*' => Http::sequence()->push('down', 503)->push('down', 503)->push('down', 503)->push($this->openaiReply($this->answer()), 200),
        ]);
        $a = $this->request()->assertStatus(202)->json('data.analysis');
        $this->assertSame('failed', $a['status']);
        $this->assertStringContainsString('No AI provider returned a usable answer', $a['error']);

        $second = $this->request()->assertStatus(202)->assertJsonPath('data.created', true)->json('data.analysis');
        $this->assertSame('done', $second['status']);
        $this->assertNotSame($a['id'], $second['id']);
    }

    public function test_a_malformed_answer_is_repaired_once(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::sequence()->push($this->anthropicReply(['summary_en' => 'incomplete']), 200)->push($this->anthropicReply($this->answer()), 200),
            'api.openai.com/*' => Http::response($this->openaiReply('I am sorry, here is some prose'), 200),
        ]);

        $a = $this->request()->assertStatus(202)->json('data.analysis');
        $runs = collect($a['runs']);

        $this->assertTrue($runs->firstWhere('provider', 'anthropic')['repaired']);
        $this->assertTrue($runs->firstWhere('provider', 'anthropic')['parsed_ok']);
        $this->assertFalse($runs->firstWhere('provider', 'openai')['parsed_ok']);
        $this->assertSame('done', $a['status']);
    }

    public function test_the_same_input_is_idempotent_and_costs_nothing_the_second_time(): void
    {
        $this->fakeEnsemble();
        $first = $this->request()->assertStatus(202)->json('data.analysis.id');
        $sentBefore = Http::recorded()->count();

        $again = $this->request()->assertStatus(200)->assertJsonPath('data.created', false)->json('data.analysis.id');

        $this->assertSame($first, $again);
        $this->assertSame($sentBefore, Http::recorded()->count(), 'no second call to any provider');
        $this->assertSame(1, $this->asSystem(fn () => AiAnalysis::withoutGlobalScopes()->count()));
    }

    public function test_a_changed_result_is_a_new_input_and_a_rejected_analysis_can_be_requested_again(): void
    {
        $this->fakeEnsemble();
        $first = $this->request()->json('data.analysis.id');

        $this->ai($this->lab)->postJson(route('ai.analyses.review', $first), ['decision' => 'rejected'])->assertOk();
        $this->assertNotSame($first, $this->request()->assertStatus(202)->json('data.analysis.id'), 'rejected: a fresh run is allowed');

        $this->asSystem(fn () => DB::table('results')->where('id', $this->order['results']['hb'])->update(['value_numeric' => 8.4]));
        $this->assertSame(2, collect([$first])->count() + 1);
        $third = $this->request()->assertStatus(202)->assertJsonPath('data.created', true)->json('data.analysis.id');
        $this->assertSame(3, $this->asSystem(fn () => AiAnalysis::withoutGlobalScopes()->count()));
        $this->assertNotContains($third, [$first]);
    }

    public function test_the_job_itself_is_idempotent(): void
    {
        $this->fakeEnsemble();
        $id = $this->request()->json('data.analysis.id');
        $calls = Http::recorded()->count();

        $this->inLab($this->lab, fn () => (new RunAiAnalysisJob($id))->handle(app(AiAnalysisRunner::class)));

        $this->assertSame($calls, Http::recorded()->count(), 'a redelivered job does not call the models again');
        $this->assertSame(2, $this->asSystem(fn () => AiAnalysisRun::withoutGlobalScopes()->count()));
    }

    public function test_the_unique_index_blocks_a_duplicate_active_input(): void
    {
        $this->fakeEnsemble();
        $this->request();
        $a = $this->theAnalysis();

        $this->expectException(UniqueConstraintViolationException::class);
        $this->asSystem(fn () => AiAnalysis::withoutGlobalScopes()->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $a->company_id, 'branch_id' => $a->branch_id, 'order_id' => $a->order_id, 'status' => 'queued', 'prompt_version' => 'x', 'schema_version' => 1,
            'payload_hash' => $a->payload_hash, 'input_hash' => $a->input_hash, 'consent_snapshot' => '{}', 'providers' => '[]',
        ]));
    }

    public function test_a_hallucinated_parameter_is_stored_unmapped_and_confidence_is_capped_low(): void
    {
        $bad = $this->answer(['findings' => [['parameter_code' => 'TROPONIN', 'direction' => 'high', 'value' => '9', 'finding' => ['en' => 'Troponin is high.', 'ur' => 'TROPONIN بہت زیادہ ہے بالکل'], 'cluster' => 'other', 'urgency' => 'routine', 'certainty' => 0.9]]]);
        $this->fakeEnsemble($bad, $bad);

        $a = $this->request()->json('data.analysis');
        $f = collect($a['findings'])->firstWhere('parameter_code', 'TROPONIN');

        $this->assertNull($f['parameter_id']);
        $this->assertSame('disagrees', $f['rule_check']);
        $this->assertSame('low', $f['confidence']['label']);
        $this->assertSame('low', $a['confidence']['label']);
        $this->assertGreaterThan(0, $a['confidence_breakdown']['rule_disagreements']);
        $this->assertStringContainsString('contradicts', collect($a['could_be_wrong'])->pluck('en')->implode(' '));
    }

    public function test_models_disagreeing_is_surfaced_not_hidden(): void
    {
        $solo = $this->answer(['findings' => [$this->answer()['findings'][0]]]);
        $this->fakeEnsemble($this->answer(), $solo);

        $a = $this->request()->json('data.analysis');
        $this->assertTrue($a['confidence']['models_disagree']);
        $mcv = collect($a['findings'])->firstWhere('parameter_code', 'MCV');
        $this->assertTrue($mcv['agreement']['models_disagree']);
        $this->assertStringContainsString('did not fully agree', collect($a['could_be_wrong'])->pluck('en')->implode(' '));
        $this->assertStringContainsString('disagree', $a['doctor_note']['en']);
    }

    public function test_a_lab_critical_value_forces_critical_urgency_whatever_the_model_says(): void
    {
        $this->asSystem(fn () => DB::table('results')->where('id', $this->order['results']['hb'])->update(['value_numeric' => 5.5, 'flag' => 'critical_low']));
        $this->fakeEnsemble();

        $a = $this->request()->json('data.analysis');
        $this->assertSame('critical', $a['urgency']);
        $this->assertStringContainsString("laboratory's critical-value procedure", $a['urgency_text']['en']);
        $this->assertSame('critical', collect($a['findings'])->firstWhere('parameter_code', 'HB')['urgency']);
    }

    public function test_review_accept_edit_reject_print_toggle(): void
    {
        $this->fakeEnsemble();
        $id = $this->request()->json('data.analysis.id');

        // cannot print before a decision
        $this->ai($this->lab)->postJson(route('ai.analyses.print', $id), ['print' => true])->assertStatus(409)->assertJsonPath('reason', 'not_reviewed');

        // edited needs text; broken Urdu is refused
        $this->ai($this->lab)->postJson(route('ai.analyses.review', $id), ['decision' => 'edited'])->assertStatus(422);
        $this->ai($this->lab)->postJson(route('ai.analyses.review', $id), ['decision' => 'edited', 'edited_text' => 'Iron deficiency anaemia likely.', 'edited_text_ur' => 'english only text with no urdu'])->assertStatus(422)->assertJsonPath('reason', 'urdu_invalid');

        $ok = $this->ai($this->lab)->postJson(route('ai.analyses.review', $id), ['decision' => 'edited', 'edited_text' => 'Iron deficiency anaemia likely; confirm with ferritin.', 'edited_text_ur' => 'Hb کم ہے، iron deficiency anaemia کا امکان ہے؛ ferritin سے تصدیق کریں۔', 'note' => 'ok'])
            ->assertOk()->assertJsonPath('data.analysis.review.decision', 'edited')->assertJsonPath('data.analysis.label', null)->assertJsonPath('data.analysis.pending_review', false);
        $this->assertSame($this->lab['path']->name, $ok->json('data.analysis.review.by'));

        $this->ai($this->lab)->postJson(route('ai.analyses.print', $id), ['print' => true])->assertOk()->assertJsonPath('data.analysis.printed_on_report', true);

        // rejecting switches printing off again
        $this->ai($this->lab)->postJson(route('ai.analyses.review', $id), ['decision' => 'rejected'])->assertOk()->assertJsonPath('data.analysis.printed_on_report', false);
        $this->assertNull($this->inLab($this->lab, fn () => $this->order['order']->fresh()->ai_summary));
    }

    public function test_the_print_hook_is_bilingual_rtl_a4_safe_and_carries_the_fixed_warning(): void
    {
        $this->fakeEnsemble();
        $id = $this->request()->json('data.analysis.id');
        $this->assertNull($this->inLab($this->lab, fn () => $this->order['order']->fresh()->ai_summary), 'nothing prints before acceptance');

        $this->ai($this->lab)->postJson(route('ai.analyses.review', $id), ['decision' => 'accepted'])->assertOk();
        $this->assertNotNull($this->inLab($this->lab, fn () => $this->order['order']->fresh()->ai_summary), 'what the doctor accepts prints by itself');
        $this->ai($this->lab)->postJson(route('ai.analyses.print', $id), ['print' => false])->assertOk();
        $this->assertNull($this->inLab($this->lab, fn () => $this->order['order']->fresh()->ai_summary), 'the switch takes it off');
        $this->ai($this->lab)->postJson(route('ai.analyses.print', $id), ['print' => true])->assertOk();

        $s = $this->inLab($this->lab, fn () => $this->order['order']->fresh()->ai_summary);
        $this->assertSame(AiWarning::EN, $s['warning']['en']);
        $this->assertSame(AiWarning::UR, $s['warning']['ur']);
        $this->assertFalse($s['warning']['removable']);
        $this->assertSame(['en' => 'ltr', 'ur' => 'rtl'], $s['dir']);
        $this->assertSame(['en' => true, 'ur' => true], $s['languages']);
        $this->assertStringContainsString('microcytic', $s['text']['en']);
        $this->assertStringContainsString('Hb', $s['text']['ur']);
        $this->assertTrue($s['layout']['a4_safe']);
        $this->assertSame('accepted', $s['decision']);

        // language choice: English only
        $this->inLab($this->lab, fn () => app(AiSettings::class)->update(['language' => 'en'], $this->lab['owner']));
        $en = $this->inLab($this->lab, fn () => $this->order['order']->fresh()->ai_summary);
        $this->assertSame(['en' => true, 'ur' => false], $en['languages']);
        $this->assertNull($en['text']['ur']);
        $this->assertSame(AiWarning::UR, $en['warning']['ur'], 'the warning always carries both languages');
    }

    public function test_urdu_that_keeps_failing_the_guard_is_hidden_never_shown_broken(): void
    {
        $broken = $this->answer(['summary_ur' => 'this is plain english pretending to be urdu text']);
        $this->fakeEnsemble($broken, $broken);

        $a = $this->request()->assertStatus(202)->json('data.analysis');
        $this->assertSame('done', $a['status']);
        $this->assertSame(['status' => 'hidden', 'hidden' => true], $a['urdu']);
        $this->assertNull($a['summary']['ur']);
        $this->assertNull($a['doctor_note']['ur']);
        $this->assertNotNull($a['summary']['en']);
        $this->assertStringContainsString('Urdu text did not pass', collect($a['could_be_wrong'])->pluck('en')->implode(' '));
        $this->assertTrue(collect($a['findings'])->every(fn ($f) => $f['text']['ur'] === null));
        $this->assertTrue(collect($a['also_consider'])->every(fn ($p) => $p['ur'] === null));

        // 4 provider calls: 2 models x (first + one regeneration)
        $this->assertSame(4, Http::recorded()->count());

        $this->ai($this->lab)->postJson(route('ai.analyses.review', $a['id']), ['decision' => 'accepted']);
        $this->ai($this->lab)->postJson(route('ai.analyses.print', $a['id']), ['print' => true]);
        $s = $this->inLab($this->lab, fn () => $this->order['order']->fresh()->ai_summary);
        $this->assertFalse($s['languages']['ur']);
        $this->assertNull($s['text']['ur']);
    }

    public function test_urdu_regenerated_once_is_marked_regenerated(): void
    {
        $broken = $this->answer(['summary_ur' => 'this is plain english pretending to be urdu text']);
        Http::fake([
            'api.anthropic.com/*' => Http::sequence()->push($this->anthropicReply($broken), 200)->push($this->anthropicReply($this->answer()), 200),
            'api.openai.com/*' => Http::sequence()->push($this->openaiReply($broken), 200)->push($this->openaiReply($this->answer()), 200),
        ]);

        $a = $this->request()->json('data.analysis');
        $this->assertSame('regenerated', $a['urdu']['status']);
        $this->assertNotNull($a['summary']['ur']);
    }

    public function test_patient_summary_needs_review_then_staff_approval_before_the_patient_sees_it(): void
    {
        $this->fakeEnsemble();
        $id = $this->request()->json('data.analysis.id');

        $this->ai($this->lab)->postJson(route('ai.analyses.patient-summary', $id), ['language' => 'en'])->assertStatus(409)->assertJsonPath('reason', 'not_reviewed');
        $this->ai($this->lab)->postJson(route('ai.analyses.review', $id), ['decision' => 'accepted']);

        $this->resetHttp();
        Http::fake(['api.anthropic.com/*' => Http::response($this->anthropicReply(['language' => 'ur', 'text' => 'آپ کے خون میں Hb کی مقدار معمول سے کم ہے۔ یہ کمپیوٹر کی مدد سے لکھا گیا ہے اور غلط بھی ہو سکتا ہے۔ براہِ کرم اپنے ڈاکٹر سے بات کریں۔']), 200)]);
        $this->ai($this->lab)->postJson(route('ai.analyses.patient-summary', $id), ['language' => 'ur'])->assertCreated()->assertJsonPath('data.analysis.patient_summary.approved', false);
        $this->assertNull($this->inLab($this->lab, fn () => $this->order['order']->fresh()->ai_patient_summary), 'not visible before approval');

        $this->ai($this->lab)->postJson(route('ai.analyses.patient-summary.approve', $id), [])->assertOk()->assertJsonPath('data.analysis.patient_summary.approved', true);
        $p = $this->inLab($this->lab, fn () => $this->order['order']->fresh()->ai_patient_summary);
        $this->assertSame('rtl', $p['dir']);
        $this->assertSame(AiWarning::UR, $p['warning']['ur']);
        $this->assertStringContainsString('Hb', $p['text']);

        // a request body never carried identifiers either
        $this->assertStringNotContainsString('zubair', $this->sentBodies());

        // regenerating withdraws the approval
        $this->ai($this->lab)->postJson(route('ai.analyses.patient-summary', $id), ['language' => 'ur'])->assertCreated();
        $this->assertNull($this->inLab($this->lab, fn () => $this->order['order']->fresh()->ai_patient_summary));
    }

    public function test_a_broken_urdu_patient_summary_is_refused(): void
    {
        $this->fakeEnsemble();
        $id = $this->request()->json('data.analysis.id');
        $this->ai($this->lab)->postJson(route('ai.analyses.review', $id), ['decision' => 'accepted']);

        $this->resetHttp();
        $bad = ['language' => 'ur', 'text' => 'Your haemoglobin is low, please see your doctor soon for advice.'];
        Http::fake(['api.anthropic.com/*' => Http::response($this->anthropicReply($bad), 200)]);
        $this->ai($this->lab)->postJson(route('ai.analyses.patient-summary', $id), ['language' => 'ur'])->assertStatus(502)->assertJsonPath('reason', 'ai_failed');
        $this->assertNull($this->theAnalysis()->patient_summary);
    }

    public function test_every_request_and_decision_is_audited_and_no_secret_or_text_is_in_the_log(): void
    {
        $this->fakeEnsemble();
        $id = $this->request()->json('data.analysis.id');
        $this->ai($this->lab)->postJson(route('ai.analyses.review', $id), ['decision' => 'accepted']);
        $this->ai($this->lab)->postJson(route('ai.analyses.print', $id), ['print' => true]);

        $actions = $this->asSystem(fn () => DB::table('audit_logs')->where('event', 'custom')->pluck('new_values')->map(fn ($v) => json_decode($v, true)['action'] ?? null)->all());
        foreach (['ai_analysis_requested', 'ai_analysis_reviewed', 'ai_print_toggled'] as $a) {
            $this->assertContains($a, $actions);
        }

        $log = $this->asSystem(fn () => DB::table('audit_logs')->where('auditable_type', 'like', '%Ai%')->orWhere('auditable_type', 'ai_settings')->get()->toJson());
        $this->assertStringNotContainsString('Low haemoglobin with low MCV', $log, 'AI text is masked in the audit log');
        $this->assertStringNotContainsString('Haemoglobin is low.', $log);
        $this->assertStringNotContainsString('sk-ant-test', $log);
        $this->assertStringNotContainsString('Zubair', $log);
        $this->assertGreaterThan(0, $this->asSystem(fn () => DB::table('audit_logs')->where('auditable_type', (new AiAnalysis)->getMorphClass())->where('event', 'created')->count()));
    }

    public function test_raw_output_is_encrypted_at_rest_and_never_returned(): void
    {
        $this->fakeEnsemble();
        $res = $this->request();

        $this->assertStringNotContainsString('raw_output', $res->getContent());
        $stored = DB::table('ai_analysis_runs')->value('raw_output');
        $this->assertStringNotContainsString('microcytic', (string) $stored);
        $this->assertNotNull(AiAnalysisRun::withoutGlobalScopes()->first()->raw_output);
        $this->assertStringNotContainsString('microcytic', (string) DB::table('ai_analyses')->value('summary_en'));
        $this->assertStringNotContainsString('Haemoglobin', (string) DB::table('ai_analysis_findings')->value('finding_text'));
    }

    public function test_findings_are_company_scoped_models(): void
    {
        $this->fakeEnsemble();
        $this->request();
        $this->assertGreaterThan(0, $this->inLab($this->lab, fn () => AiAnalysisFinding::query()->count()));
        $this->app['auth']->forgetGuards();
        $this->assertSame(0, AiAnalysisFinding::query()->count(), 'fail-closed without a tenant');
    }
}
