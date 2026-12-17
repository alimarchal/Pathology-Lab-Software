<?php

namespace App\Support\Ai;

/** Fixed bilingual wording composed by the engine itself (never by a model): doctor note, limitation notes, labels. Urdu keeps terms in English inline. */
final class AiTexts
{
    public const DIRECTION_UR = ['low' => 'کم', 'high' => 'زیادہ', 'critical_low' => 'انتہائی کم', 'critical_high' => 'انتہائی زیادہ', 'abnormal' => 'غیر معمولی', 'normal' => 'معمول کے مطابق'];

    public const LABEL_EN = ['high' => 'High', 'medium' => 'Medium', 'low' => 'Low'];

    public const LABEL_UR = ['high' => 'زیادہ', 'medium' => 'درمیانہ', 'low' => 'کم'];

    public const URGENCY_EN = ['routine' => 'routine', 'soon' => 'soon', 'urgent' => 'urgent', 'critical' => 'critical'];

    public const URGENCY_UR = ['routine' => 'معمول', 'soon' => 'جلد', 'urgent' => 'فوری', 'critical' => 'نہایت فوری'];

    /** @return array{en: string, ur: string} */
    public static function criticalLab(): array
    {
        return ['en' => 'A critical laboratory value is present: follow the laboratory\'s critical-value procedure.', 'ur' => 'ایک critical لیبارٹری ویلیو موجود ہے: لیبارٹری کے critical-value طریقۂ کار پر عمل کریں۔'];
    }

    /** @return list<array{en: string, ur: string}> */
    public static function limitation(string $key, array $vars = []): array
    {
        $n = (string) ($vars['n'] ?? '');

        return match ($key) {
            'models_disagree' => [['en' => 'The AI models did not fully agree with each other on some findings.', 'ur' => 'کچھ نتائج پر AI ماڈلز آپس میں مکمل متفق نہیں تھے۔']],
            'low_confidence' => [['en' => 'Overall confidence is low; treat every statement here as a question to check, not as an answer.', 'ur' => 'مجموعی اعتماد کم ہے؛ یہاں ہر بات کو جواب نہیں بلکہ جانچنے کا سوال سمجھیں۔']],
            'rule_disagreement' => [['en' => 'At least one AI statement contradicts the laboratory\'s own flags or values; the laboratory data takes precedence.', 'ur' => 'کم از کم ایک AI بیان لیبارٹری کے اپنے flags یا ویلیوز سے متصادم ہے؛ لیبارٹری ڈیٹا کو فوقیت حاصل ہے۔']],
            'missed_flags' => [['en' => "The AI did not comment on {$n} laboratory-flagged result(s); review the full result sheet.", 'ur' => "AI نے لیبارٹری کے flagged {$n} نتیجے/نتائج پر کوئی رائے نہیں دی؛ پوری رزلٹ شیٹ دیکھیں۔"]],
            'single_model' => [['en' => 'Only one AI model answered, so no cross-model agreement could be checked.', 'ur' => 'صرف ایک AI ماڈل نے جواب دیا، اس لیے ماڈلز کے درمیان اتفاق کی جانچ ممکن نہیں تھی۔']],
            'urdu_hidden' => [['en' => 'The Urdu text did not pass the quality check and is hidden; the English text is complete.', 'ur' => 'اردو متن معیار کی جانچ میں کامیاب نہیں ہوا اس لیے چھپایا گیا ہے؛ انگریزی متن مکمل ہے۔']],
            default => [],
        };
    }

    /**
     * 3-5 line note composed from the consolidated result (so it reflects the average of the models, not one model's voice).
     *
     * @param  list<array<string, mixed>>  $findings
     * @param  list<string>  $followCodes
     * @return array{en: string, ur: string}
     */
    public static function doctorNote(array $findings, float $score, string $label, int $modelsOk, bool $disagree, string $urgency, array $followCodes): array
    {
        $abn = array_values(array_filter($findings, fn ($f) => $f['direction'] !== 'normal' && ($f['parameter_code'] ?? null) !== null));
        $top = array_slice($abn, 0, 4);
        $pct = (int) round($score * 100);
        $codes = implode(', ', $followCodes);

        $en = [];
        $ur = [];
        $en[] = $top === [] ? 'No abnormal findings were reported.' : 'Key findings: '.implode(', ', array_map(fn ($f) => $f['parameter_code'].' '.str_replace('_', ' ', $f['direction']), $top)).'.';
        $ur[] = $top === [] ? 'کوئی غیر معمولی نتیجہ رپورٹ نہیں ہوا۔' : 'اہم نتائج: '.implode('، ', array_map(fn ($f) => $f['parameter_code'].' ('.self::DIRECTION_UR[$f['direction']].')', $top)).'۔';

        $agreeEn = $modelsOk < 2 ? 'Only one model was used.' : ($disagree ? 'The models disagree on some findings.' : 'The models agree.');
        $agreeUr = $modelsOk < 2 ? 'صرف ایک ماڈل استعمال ہوا۔' : ($disagree ? 'کچھ نتائج پر ماڈلز میں اختلاف ہے۔' : 'ماڈلز متفق ہیں۔');
        $en[] = 'Overall confidence: '.self::LABEL_EN[$label]." ({$pct}%). {$agreeEn}";
        $ur[] = 'مجموعی اعتماد: '.self::LABEL_UR[$label]." ({$pct}%)۔ {$agreeUr}";

        $en[] = $codes === '' ? 'No follow-up test suggested.' : "Suggested follow-up: {$codes}.";
        $ur[] = $codes === '' ? 'کوئی مزید ٹیسٹ تجویز نہیں کیا گیا۔' : 'تجویز کردہ مزید ٹیسٹ: '.implode('، ', $followCodes).'۔';

        $en[] = 'Urgency: '.self::URGENCY_EN[$urgency].'.';
        $ur[] = 'فوری ضرورت: '.self::URGENCY_UR[$urgency].'۔';

        $en[] = 'This may be wrong: please consider other possibilities.';
        $ur[] = 'یہ غلط بھی ہو سکتا ہے: براہِ کرم دیگر امکانات پر بھی غور کریں۔';

        return ['en' => implode("\n", $en), 'ur' => implode("\n", $ur)];
    }
}
