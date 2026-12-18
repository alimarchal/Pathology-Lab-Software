<?php

namespace App\Services\Sms;

use App\Services\Reports\Delivery\DeliveryPayload;
use Illuminate\Validation\ValidationException;

/** English and Urdu message texts with {placeholders}. A company may override a text; an empty override falls back to the built-in one. */
class SmsTemplates
{
    public const KEYS = ['report_ready', 'report_bundle', 'test'];

    public const LOCALES = ['en', 'ur'];

    /** Placeholders each template may use. */
    public const ALLOWED = ['report_ready' => ['lab', 'report', 'link', 'hint'], 'report_bundle' => ['lab', 'count', 'link', 'hint'], 'test' => ['lab']];

    public function __construct(private readonly SmsSettings $settings) {}

    /** @return array<string, array<string, string>> effective texts: locale => template => text */
    public function effective(?string $companyId = null): array
    {
        $over = $this->settings->templateOverrides($companyId);
        $out = [];

        foreach (self::LOCALES as $l) {
            foreach (self::KEYS as $k) {
                $custom = $over[$l][$k] ?? null;
                $out[$l][$k] = is_string($custom) && trim($custom) !== '' ? $custom : (string) config("sms.templates.{$l}.{$k}");
            }
        }

        return $out;
    }

    /** @param  array<string, scalar>  $vars */
    public function render(string $key, string $locale, array $vars, ?string $companyId = null): string
    {
        $locale = in_array($locale, self::LOCALES, true) ? $locale : 'en';
        $text = $this->effective($companyId)[$locale][$key] ?? '';
        $text = preg_replace_callback('/\{(\w+)\}/', fn ($m) => array_key_exists($m[1], $vars) ? (string) $vars[$m[1]] : $m[0], $text) ?? $text;

        return trim($text);
    }

    /** The report-ready text for a delivery payload (single report or visit bundle), in the payload's language. */
    public function forPayload(DeliveryPayload $p, ?string $companyId = null): string
    {
        $bundle = $p->bundleCount > 1;

        $hint = $p->pinHint;

        if ($p->locale === 'ur') {
            // the payload carries the English hint; say the same thing in Urdu
            foreach ([[true, true], [true, false], [false, true]] as [$pin, $dob]) {
                if ($hint === self::hint($pin, $dob, 'en')) {
                    $hint = self::hint($pin, $dob, 'ur');

                    break;
                }
            }
        }

        return $this->render($bundle ? 'report_bundle' : 'report_ready', $p->locale, ['lab' => $p->labName, 'report' => $p->reportNo, 'count' => $p->bundleCount, 'link' => $p->link, 'hint' => $hint], $companyId);
    }

    /** The "how to open it" line, in the language of the message. */
    public static function hint(bool $hasPin, bool $requireDob, string $locale): string
    {
        if ($locale === 'ur') {
            return match (true) {
                $hasPin && $requireDob => 'کھولنے کے لیے مریض کی تاریخ پیدائش اور لیب کا دیا ہوا پن درج کریں۔',
                $hasPin => 'کھولنے کے لیے لیب کا دیا ہوا پن درج کریں۔',
                $requireDob => 'کھولنے کے لیے مریض کی تاریخ پیدائش درج کریں۔',
                default => '',
            };
        }

        return match (true) {
            $hasPin && $requireDob => "To open it, enter the patient's date of birth and the PIN given to you by the laboratory.",
            $hasPin => 'To open it, enter the PIN given to you by the laboratory.',
            $requireDob => "To open it, enter the patient's date of birth.",
            default => '',
        };
    }

    /**
     * Check texts a company wants to save.
     *
     * @param  array<string, array<string, ?string>>  $texts
     * @return array<string, array<string, string>> cleaned overrides
     */
    public function validate(array $texts): array
    {
        $clean = [];
        $errors = [];
        $max = (int) config('sms.max_template_chars', 480);

        foreach (self::LOCALES as $l) {
            foreach (self::KEYS as $k) {
                $text = trim((string) ($texts[$l][$k] ?? ''));

                if ($text === '') {
                    continue;
                }

                if (mb_strlen($text) > $max) {
                    $errors["templates.{$l}.{$k}"] = "Keep this text under {$max} characters.";
                }

                preg_match_all('/\{(\w+)\}/', $text, $m);
                $bad = array_diff($m[1], self::ALLOWED[$k]);

                if ($bad !== []) {
                    $errors["templates.{$l}.{$k}"] = 'Unknown placeholder {'.reset($bad).'}. Allowed: {'.implode('}, {', self::ALLOWED[$k]).'}.';
                }

                if (in_array($k, ['report_ready', 'report_bundle'], true) && ! str_contains($text, '{link}')) {
                    $errors["templates.{$l}.{$k}"] = 'The text must contain {link}, otherwise the patient cannot open the report.';
                }

                $clean[$l][$k] = $text;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $clean;
    }
}
