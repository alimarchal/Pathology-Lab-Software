<?php

namespace App\Services\Ai;

/**
 * Removes identifiers from free text before it can leave the server: e-mails, URLs, CNIC, phone numbers, long digit runs (MRN / order /
 * invoice numbers), dates, names introduced by a title or a relationship cue, and every term of the per-patient denylist (the patient's
 * own name, guardian, address, ids). It is a safety net layered with the payload allow-list and the final leak assertion in AiPayloadBuilder.
 */
class PhiScrubber
{
    private const NAME = "[\\p{Lu}][\\p{L}'’.-]+(?:\\s+[\\p{Lu}][\\p{L}'’.-]+){0,3}";

    /**
     * @param  list<string>  $denylist  terms that must never survive (names, address words, ids)
     */
    public function scrub(?string $text, array $denylist = [], int $maxChars = 600): string
    {
        $t = trim((string) $text);

        if ($t === '') {
            return '';
        }

        $t = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $t) ?? '';

        $rules = [
            '/[\p{L}0-9._%+-]+@[\p{L}0-9.-]+\.[\p{L}]{2,}/u' => '[email]',
            '~\b(?:https?://|www\.)\S+~iu' => '[link]',
            '/\b\d{5}[-\s]?\d{7}[-\s]?\d\b/u' => '[id]',
            '/\b(?:mrn|ord|order|inv|invoice|sample|barcode|reg|registration|file|uhid|ref|reference|receipt|token|cnic|nic|passport|id)\b[\s:#.\-]*(?:no\.?|number|#)?[\s:#.\-]*(?=[A-Z0-9\/_-]*\d)[A-Z0-9][A-Z0-9\/_-]{2,}/iu' => '[id]',
            '/\b[A-Z]{2,6}[-\/_]?\d{3,}(?:[-\/_]\d+)*\b/u' => '[id]',
            '/\d{6,}/u' => '[number]',
            '/\b\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4}\b|\b\d{4}-\d{2}-\d{2}\b/u' => '[date]',
            '/\b\d{1,2}(?:st|nd|rd|th)?\s+(?:jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec)[a-z]*\.?,?\s+\d{2,4}\b/iu' => '[date]',
            '/\b(?:jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec)[a-z]*\.?\s+\d{1,2}(?:st|nd|rd|th)?,?\s+\d{2,4}\b/iu' => '[date]',
            '/\b(?i:mr|mrs|ms|miss|dr|prof|master|baby|sir|madam|sahib|sahiba|begum|janab|mohtarma|hafiz|haji|syed|sheikh)\b\.?\s+'.self::NAME.'/u' => '[name]',
            '/\b(?i:s\/o|d\/o|w\/o|c\/o|son of|daughter of|wife of|husband of|father of|mother of|brother of|sister of|guardian|attendant|referred by|ref by|seen by|consultant|physician|doctor)\b[\s:,-]*(?:is\s+)?'.self::NAME.'/u' => '[name]',
            '/\b(?i:patient|pt|name|named|called|known as|aka|contact)\b\s*(?i:name)?\s*(?:is|:|=|-)\s*'.self::NAME.'/u' => '[name]',
        ];

        // phone-like runs (digits with spaces, dashes, brackets): only when they hold 9+ digits, so "Hb 8.2 7.1" survives
        $t = preg_replace_callback('/(?<![\w])(?:\+|00)?\d[\d\s().-]{7,}\d(?![\w])/u', fn ($m) => strlen(preg_replace('/\D/', '', $m[0]) ?? '') >= 9 ? '[number]' : $m[0], $t) ?? $t;

        foreach ($rules as $pattern => $replacement) {
            $t = preg_replace($pattern, $replacement, $t) ?? $t;
        }

        foreach (self::terms($denylist) as $term) {
            $t = preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($term, '/').'(?![\p{L}\p{N}])/iu', '[redacted]', $t) ?? $t;
        }

        $t = trim(preg_replace('/\s{2,}/u', ' ', $t) ?? $t);

        return mb_strlen($t) > $maxChars ? rtrim(mb_substr($t, 0, $maxChars)).'…' : $t;
    }

    /** Terms found in $text (case-insensitive, whole token), used as the last-line leak assertion. @param list<string> $denylist @return list<string> */
    public function leaks(string $text, array $denylist): array
    {
        $found = [];
        $digits = preg_replace('/\D+/', '', $text) ?? '';

        foreach (self::terms($denylist) as $term) {
            if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($term, '/').'(?![\p{L}\p{N}])/iu', $text)) {
                $found[] = $term;
            }
        }

        foreach ($denylist as $raw) {
            $d = preg_replace('/\D+/', '', (string) $raw) ?? '';

            if (strlen($d) >= 7 && str_contains($digits, $d)) {
                $found[] = $raw;
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Whole values plus their word parts (>= 3 letters, or numeric parts >= 3 digits), longest first.
     *
     * @param  list<string>  $denylist
     * @return list<string>
     */
    public static function terms(array $denylist): array
    {
        $terms = [];

        foreach ($denylist as $value) {
            $value = trim((string) $value);

            if ($value === '') {
                continue;
            }

            mb_strlen($value) >= 3 && $terms[$value] = true;

            foreach (preg_split('/[^\p{L}\p{N}]+/u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                if (mb_strlen($part) >= 3 && ! in_array(mb_strtolower($part), ['the', 'and', 'road', 'street', 'house', 'near', 'block', 'sector', 'town', 'colony', 'phase', 'flat', 'floor', 'lane', 'mohalla'], true)) {
                    $terms[$part] = true;
                }
            }
        }

        $list = array_keys($terms);
        usort($list, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        return $list;
    }
}
