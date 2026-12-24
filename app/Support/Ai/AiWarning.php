<?php

namespace App\Support\Ai;

use App\Support\Lab\LabSettings;

/**
 * The mandatory warning (addendum 17b): may be wrong, not a diagnosis, show the report to a doctor. Never model-generated and never switched off. A lab may
 * put it in its own words (Settings > Report extras, `reports.ai_warning`); an empty text goes back to this one.
 * It is attached to every API response that carries AI text and to the `ai_summary` print payload.
 */
final class AiWarning
{
    public const VERSION = 2;

    public const EN = 'This analysis was prepared by artificial intelligence and may be wrong. It is not a diagnosis. For a complete diagnosis and treatment, please show this report to a qualified doctor.';

    public const UR = 'یہ تجزیہ مصنوعی ذہانت نے تیار کیا ہے اور غلط بھی ہو سکتا ہے۔ یہ تشخیص نہیں ہے۔ مکمل تشخیص اور علاج کے لیے یہ رپورٹ اپنے مستند ڈاکٹر کو ضرور دکھائیں۔';

    /** Label shown until a doctor accepts the analysis. */
    public const PENDING_EN = 'AI-generated, pending doctor review';

    public const PENDING_UR = 'مصنوعی ذہانت سے تیار کردہ، ڈاکٹر کے جائزے کا منتظر';

    public const KEY = 'reports.ai_warning';

    /**
     * The lab's own wording where it wrote one, else the standard text.
     *
     * @return array{en: string, ur: string}
     */
    public static function texts(mixed $stored = null): array
    {
        $text = fn (string $k, string $standard) => is_array($stored) && is_string($stored[$k] ?? null) && trim($stored[$k]) !== '' ? trim($stored[$k]) : $standard;

        return ['en' => $text('en', self::EN), 'ur' => $text('ur', self::UR)];
    }

    /** @return array{version: int, en: string, ur: string, pending: array{en: string, ur: string}, dir: array{en: string, ur: string}, removable: bool} */
    public static function payload(): array
    {
        return [
            'version' => self::VERSION, ...self::texts(LabSettings::get(self::KEY)),
            'pending' => ['en' => self::PENDING_EN, 'ur' => self::PENDING_UR],
            'dir' => ['en' => 'ltr', 'ur' => 'rtl'],
            'removable' => false,
        ];
    }
}
