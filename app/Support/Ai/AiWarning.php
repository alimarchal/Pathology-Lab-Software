<?php

namespace App\Support\Ai;

/**
 * The mandatory warning (addendum 17b). A fixed constant: never model-generated, never configurable, never switched off.
 * It is attached to every API response that carries AI text and to the `ai_summary` print payload.
 */
final class AiWarning
{
    public const VERSION = 1;

    public const EN = 'AI-assisted analysis — may be wrong. It is not a diagnosis. Please consider other possibilities and clinical context.';

    public const UR = 'مصنوعی ذہانت کا تجزیہ — غلط بھی ہو سکتا ہے۔ یہ تشخیص نہیں ہے۔ براہِ کرم دیگر امکانات اور مریض کی طبی صورتِ حال کو بھی مدِ نظر رکھیں۔';

    /** Label shown until a doctor accepts the analysis. */
    public const PENDING_EN = 'AI-generated, pending doctor review';

    public const PENDING_UR = 'مصنوعی ذہانت سے تیار کردہ، ڈاکٹر کے جائزے کا منتظر';

    /** @return array{version: int, en: string, ur: string, pending: array{en: string, ur: string}, dir: array{en: string, ur: string}, removable: bool} */
    public static function payload(): array
    {
        return [
            'version' => self::VERSION, 'en' => self::EN, 'ur' => self::UR,
            'pending' => ['en' => self::PENDING_EN, 'ur' => self::PENDING_UR],
            'dir' => ['en' => 'ltr', 'ur' => 'rtl'],
            'removable' => false,
        ];
    }
}
