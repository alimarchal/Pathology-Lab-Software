<?php

namespace Tests\Support;

use App\Models\Ai\AiAnalysis;
use App\Models\Catalog\Test;
use App\Models\Order\Order;
use App\Models\Party\Patient;
use App\Services\Ai\AiSettings;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** A lab with AI switched on (keys faked), an identifiable patient and an order whose results look like iron-deficiency anaemia + normal glucose. */
trait BuildsAiFixtures
{
    use BuildsLabFixtures;

    public const NAME = 'Zubair Ahmed Khanzada';

    public const CNIC = '35202-1234567-1';

    public const PHONE = '0300-1112223';

    public const MRN = 'MRN-2026-004455';

    public const ORDER_NO = 'ORD-20269911';

    protected function bootAi(array $settings = []): array
    {
        $lab = $this->bootLab('Ai Lab');

        config([
            'ai.enabled' => true,
            'ai.default_providers' => ['anthropic', 'openai', 'gemini'],
            'ai.default_ensemble_size' => 2,
            'ai.providers.anthropic.key' => 'sk-ant-test', 'ai.providers.openai.key' => 'sk-oa-test', 'ai.providers.gemini.key' => 'gm-test', 'ai.providers.deepseek.key' => 'ds-test',
            'ai.http.backoff_ms' => [0, 0, 0],
        ]);

        Sleep::fake();
        Http::preventStrayRequests();

        $this->inLab($lab, function () use ($lab, $settings) {
            $s = app(AiSettings::class);
            $s->acceptConsent($lab['owner']);
            $s->update($settings + ['enabled' => true], $lab['owner']);
        });

        return $lab;
    }

    /** @return array{order: Order, patient: Patient, items: array<string, string>, results: array<string, string>} */
    protected function aiOrder(array $lab, array $flags = []): array
    {
        $flags += ['hb' => ['7.9', 'low'], 'mcv' => ['68', 'low'], 'mch' => ['22', 'low'], 'glu' => ['92', 'normal']];

        static $n = 0;
        $n++;
        $suffix = $n === 1 ? '' : "-{$n}";

        return $this->asSystem(function () use ($lab, $flags, $suffix) {
            $cid = $lab['company']->id;
            $patient = Patient::factory()->forBranch($lab['branch'])->create(['name' => self::NAME, 'sex' => 'male', 'dob' => now()->subYears(34)->toDateString(), 'cnic' => self::CNIC, 'phone' => self::PHONE, 'mrn' => self::MRN.$suffix, 'address' => 'House 12 Street 5 Gulberg Lahore', 'city' => 'Lahore', 'guardian_name' => 'Rashid Mahmood']);
            $order = Order::factory()->forBranch($lab['branch'])->create(['patient_id' => $patient->id, 'order_no' => $suffix === '' ? self::ORDER_NO : 'ORD-2026'.random_int(1000, 9999).'X', 'clinical_notes' => 'Fatigue for 2 months. Mr. Zubair called from 0300-1112223, CNIC 35202-1234567-1, ref MRN-2026-004455.']);

            $hbItem = $this->makeOrderItem($lab, $patient, $lab['hb'], $order);
            $gluItem = $this->makeOrderItem($lab, $patient, $lab['glu'], $order);

            $extra = [];
            foreach (['mcv' => 'MCV', 'mch' => 'MCH'] as $key => $code) {
                $extra[$key] = DB::table('test_parameters')->where('test_id', $lab['hb']->id)->where('code', $code)->value('id') ?? $this->ins('test_parameters', ['company_id' => $cid, 'test_id' => $lab['hb']->id, 'kind' => 'parameter', 'code' => $code, 'name' => $code, 'result_type' => 'numeric', 'decimals' => 1, 'sort_order' => 5]);
            }

            $tech = $lab['tech']->id;
            $row = fn (string $item, string $param, string $unit, array $f, array $range) => $this->ins('results', [
                'company_id' => $cid, 'order_item_id' => $item, 'parameter_id' => $param, 'value_numeric' => $f[0], 'unit_snapshot' => $unit, 'flag' => $f[1], 'status' => 'entered',
                'entered_by' => $tech, 'entered_at' => now(), 'ref_low' => $range[0], 'ref_high' => $range[1], 'ref_critical_low' => $range[2] ?? null, 'ref_critical_high' => $range[3] ?? null,
            ]);

            $results = [
                'hb' => $row($hbItem->id, $lab['params']['hb'], 'g/dL', $flags['hb'], [13, 17, 7, 20]),
                'mcv' => $row($hbItem->id, $extra['mcv'], 'fL', $flags['mcv'], [80, 100]),
                'mch' => $row($hbItem->id, $extra['mch'], 'pg', $flags['mch'], [27, 33]),
                'glu' => $row($gluItem->id, $lab['params']['glu'], 'mg/dL', $flags['glu'], [70, 100, 40, 400]),
            ];

            return ['order' => $order, 'patient' => $patient, 'items' => ['hb' => $hbItem->id, 'glu' => $gluItem->id], 'results' => $results];
        });
    }

    /** A schema-valid answer: iron-deficiency pattern. @return array<string, mixed> */
    protected function answer(array $over = []): array
    {
        return array_replace([
            'summary_en' => 'Low haemoglobin with low MCV and MCH: a microcytic hypochromic pattern.',
            'summary_ur' => 'Hb کم ہے اور MCV اور MCH بھی کم ہیں، یعنی microcytic hypochromic پیٹرن ہے۔',
            'urgency' => 'soon',
            'urgency_text' => ['en' => 'Review within days.', 'ur' => 'چند دنوں میں جائزہ لیں۔'],
            'findings' => [
                ['parameter_code' => 'HB', 'direction' => 'low', 'value' => '7.9', 'finding' => ['en' => 'Haemoglobin is low.', 'ur' => 'HB کی سطح 7.9 g/dL ہے جو معمول سے کم ہے۔'], 'evidence' => 'HB 7.9 g/dL (13-17)', 'cluster' => 'microcytic_anaemia', 'urgency' => 'soon', 'certainty' => 0.9, 'followup_test_codes' => ['FERRITIN', 'NOSUCHTEST']],
                ['parameter_code' => 'MCV', 'direction' => 'low', 'value' => '68', 'finding' => ['en' => 'MCV is low.', 'ur' => 'MCV کی قدر 68 fL ہے جو کم ہے۔'], 'evidence' => 'MCV 68 fL (80-100)', 'cluster' => 'microcytic_anaemia', 'urgency' => 'routine', 'certainty' => 0.8, 'followup_test_codes' => []],
            ],
            'interpretations' => [['rank' => 1, 'text' => ['en' => 'Iron deficiency is the leading possibility.', 'ur' => 'iron deficiency سب سے زیادہ امکان ہے۔'], 'supporting_parameter_codes' => ['HB', 'MCV']]],
            'also_consider' => [['en' => 'Thalassaemia trait.', 'ur' => 'thalassaemia trait کا امکان بھی دیکھیں۔']],
            'could_be_wrong' => [['en' => 'Single time point.', 'ur' => 'صرف ایک وقت کا ٹیسٹ ہے۔']],
            'follow_up' => [['code' => 'FERRITIN', 'reason' => ['en' => 'Check iron stores.', 'ur' => 'iron stores کی جانچ کریں۔']]],
        ], $over);
    }

    /** Forget earlier Http::fake() stubs and recorded calls (the first matching stub otherwise wins). */
    protected function resetHttp(): void
    {
        app()->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
        Http::preventStrayRequests();
    }

    protected function anthropicReply(array $answer, int $in = 1200, int $out = 500): array
    {
        return ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'record_analysis', 'input' => $answer]], 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => $in, 'output_tokens' => $out]];
    }

    protected function openaiReply(array|string $answer, int $in = 1100, int $out = 450): array
    {
        return ['choices' => [['message' => ['role' => 'assistant', 'content' => is_string($answer) ? $answer : json_encode($answer, JSON_UNESCAPED_UNICODE)], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $out]];
    }

    protected function geminiReply(array|string $answer, int $in = 1000, int $out = 400): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => is_string($answer) ? $answer : json_encode($answer, JSON_UNESCAPED_UNICODE)]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => $in, 'candidatesTokenCount' => $out]];
    }

    /** Anthropic + OpenAI both answer (the default 2-model ensemble). */
    protected function fakeEnsemble(?array $anthropic = null, ?array $openai = null): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response($this->anthropicReply($anthropic ?? $this->answer()), 200),
            'api.openai.com/*' => Http::response($this->openaiReply($openai ?? $this->answer()), 200),
        ]);
    }

    protected function ai(array $lab, string $who = 'path'): static
    {
        return $this->as($lab[$who]);
    }

    /** Every outgoing request body as one lower-cased string. */
    protected function sentBodies(): string
    {
        return mb_strtolower(Http::recorded()->map(fn (array $pair) => $pair[0] instanceof Request ? $pair[0]->body() : '')->implode("\n"));
    }

    protected function checksum(): string
    {
        return md5(json_encode(DB::table('results')->orderBy('id')->get()->all()).json_encode(DB::table('order_items')->orderBy('id')->get()->all()));
    }

    protected function seedFerritinTest(array $lab): Test
    {
        return $this->asSystem(fn () => Test::factory()->state(['company_id' => $lab['company']->id, 'department_id' => $lab['hem']->id])->create(['code' => 'FERRITIN', 'name' => 'Serum Ferritin']));
    }

    protected function theAnalysis(): AiAnalysis
    {
        return $this->asSystem(fn () => AiAnalysis::withoutGlobalScopes()->latest('created_at')->firstOrFail());
    }
}
