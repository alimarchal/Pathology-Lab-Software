<?php

namespace App\Services\Messaging\WhatsApp;

use App\Models\Messaging\WhatsAppSetting;

/**
 * The seven business-initiated messages and the exact body each Meta template needs. {{1}}.. are positional variables, in the order of 'vars'.
 * Create them in Meta Business Manager with category Utility (see docs/whatsapp-setup.md); names and language codes are editable per company.
 */
final class TemplateCatalog
{
    /** @var array<string, array{vars: list<string>, header: ?string, en: string, ur: string}> */
    public const PURPOSES = [
        'report_ready' => [
            'vars' => ['lab', 'report_no', 'link'], 'header' => null,
            'en' => '{{1}}: your report {{2}} is ready. Open it here: {{3}}',
            'ur' => '{{1}}: آپ کی رپورٹ {{2}} تیار ہے۔ یہاں کھولیں: {{3}}',
        ],
        'report_document' => [
            'vars' => ['lab', 'patient', 'report_no', 'link'], 'header' => 'document',
            'en' => '{{1}}: the report {{3}} of {{2}} is attached as a PDF. If it does not open, use this secure link: {{4}}',
            'ur' => '{{1}}: {{2}} کی رپورٹ {{3}} پی ڈی ایف کی صورت میں منسلک ہے۔ اگر نہ کھلے تو یہ محفوظ لنک استعمال کریں: {{4}}',
        ],
        'report_amended' => [
            'vars' => ['lab', 'patient', 'report_no', 'link'], 'header' => 'document',
            'en' => '{{1}}: AMENDED report {{3}} of {{2}} is attached as a PDF. It replaces the earlier version. Secure link: {{4}}',
            'ur' => '{{1}}: {{2}} کی ترمیم شدہ رپورٹ {{3}} منسلک ہے۔ یہ پچھلی رپورٹ کی جگہ لیتی ہے۔ محفوظ لنک: {{4}}',
        ],
        'appointment_confirmation' => [
            'vars' => ['lab', 'when', 'where'], 'header' => null,
            'en' => '{{1}}: your appointment is confirmed for {{2}} at {{3}}. Reply STOP to stop messages.',
            'ur' => '{{1}}: آپ کی اپائنٹمنٹ {{2}} کو {{3}} پر طے ہو گئی ہے۔ پیغامات بند کرنے کے لیے STOP لکھیں۔',
        ],
        'appointment_reminder' => [
            'vars' => ['lab', 'when', 'where'], 'header' => null,
            'en' => '{{1}}: reminder of your appointment on {{2}} at {{3}}. Reply STOP to stop messages.',
            'ur' => '{{1}}: {{2}} کو {{3}} پر آپ کی اپائنٹمنٹ کی یاد دہانی۔ پیغامات بند کرنے کے لیے STOP لکھیں۔',
        ],
        'payment_receipt' => [
            'vars' => ['lab', 'receipt_no', 'amount'], 'header' => null,
            'en' => '{{1}}: payment received, receipt {{2}}, amount {{3}}. Thank you.',
            'ur' => '{{1}}: ادائیگی موصول ہوئی، رسید {{2}}، رقم {{3}}۔ شکریہ۔',
        ],
        'due_balance' => [
            'vars' => ['lab', 'invoice_no', 'amount'], 'header' => null,
            'en' => '{{1}}: invoice {{2}} has a balance of {{3}} due. Please pay at your next visit.',
            'ur' => '{{1}}: انوائس {{2}} پر {{3}} بقایا ہیں۔ براہ کرم اگلی آمد پر ادا کریں۔',
        ],
        'portal_login' => [
            'vars' => ['lab', 'link', 'username', 'password'], 'header' => null,
            'en' => '{{1}}: view your reports online at {{2}}. User: {{3}}  Temporary password: {{4}} (you will be asked to change it).',
            'ur' => '{{1}}: اپنی رپورٹس آن لائن دیکھیں: {{2}} صارف: {{3}} عارضی پاس ورڈ: {{4}} (آپ سے اسے بدلنے کو کہا جائے گا)۔',
        ],
    ];

    /** @return list<string> */
    public static function purposes(): array
    {
        return array_keys(self::PURPOSES);
    }

    public static function known(string $purpose): bool
    {
        return isset(self::PURPOSES[$purpose]);
    }

    /**
     * Template name and language code for a purpose, the company's mapping first, then the defaults in config/whatsapp.php.
     *
     * @return array{name: string, language: string}
     */
    public static function resolve(string $purpose, string $locale, ?WhatsAppSetting $setting = null): array
    {
        $locale = $locale === 'ur' ? 'ur' : 'en';
        $map = ($setting?->templates ?? [])[$purpose] ?? [];
        $name = trim((string) ($map['name'] ?? '')) ?: (string) config("whatsapp.templates.{$purpose}", $purpose);
        $language = trim((string) ($map[$locale] ?? '')) ?: (string) config("whatsapp.languages.{$locale}", $locale);

        return ['name' => $name, 'language' => $language];
    }

    /**
     * Map {variable => value} to the ordered text parameters of the body. A missing variable is an error (Meta rejects empty parameters).
     *
     * @param  array<string, scalar>  $params
     * @return list<array{type: string, text: string}>
     */
    public static function bodyParameters(string $purpose, array $params): array
    {
        $out = [];

        foreach (self::PURPOSES[$purpose]['vars'] as $var) {
            $value = trim((string) ($params[$var] ?? ''));

            if ($value === '') {
                throw new \InvalidArgumentException("Template variable [{$var}] is required for [{$purpose}].");
            }

            // Meta forbids newlines / tabs / 4+ spaces inside a body parameter
            $out[] = ['type' => 'text', 'text' => mb_substr(preg_replace('/[\r\n\t]+| {4,}/', ' ', $value) ?? $value, 0, 1000)];
        }

        return $out;
    }
}
