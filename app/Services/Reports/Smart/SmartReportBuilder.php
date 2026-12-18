<?php

namespace App\Services\Reports\Smart;

use App\Support\Reports\ParameterGlossary;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The optional patient-friendly page of a printed report ("smart report"): built ONLY from the approved results already on the report, the lab's own
 * reference ranges and flags, and height / weight that staff recorded for this patient. It never invents a number (no height or weight = no BMI / BMR
 * block), never interprets a result as a diagnosis, and never reads AI output (the AI block is a separate, separately enabled part of the report).
 * Deterministic and offline: the glossary is static text (see ParameterGlossary, which is pending clinician review).
 */
class SmartReportBuilder
{
    private const MAX_ATTENTION = 12;

    private const MAX_MEANINGS = 14;

    private const ATTENTION_FLAGS = ['low', 'high', 'critical_low', 'critical_high', 'abnormal', 'borderline'];

    /**
     * @param  list<array<string, mixed>>  $sections  the report's sections (ReportDataBuilder output)
     * @param  array{sex: string, dob: string, order_date: CarbonImmutable}  $patient
     * @return array<string, mixed>|null null when there is nothing to say (no printable result)
     */
    public function build(string $companyId, string $patientId, array $sections, array $patient): ?array
    {
        $attention = [];
        $meanings = [];
        $seen = [];

        foreach ($sections as $section) {
            foreach ($section['rows'] ?? [] as $row) {
                if (($row['type'] ?? '') !== 'param') {
                    continue;
                }

                $gloss = ParameterGlossary::find($row['code'] ?? null, $row['name'] ?? null);
                $flag = (string) ($row['flag'] ?? 'normal');

                if (in_array($flag, self::ATTENTION_FLAGS, true)) {
                    $attention[] = $this->attentionItem($row, $flag, $gloss);
                }

                if ($gloss !== null && ! isset($seen[$gloss['key']])) {
                    $seen[$gloss['key']] = true;
                    $meanings[] = ['name' => (string) $row['name'], 'en' => $gloss['en'], 'ur' => $gloss['ur'], 'attention' => in_array($flag, self::ATTENTION_FLAGS, true)];
                }
            }
        }

        if ($attention === [] && $meanings === []) {
            return null;
        }

        usort($meanings, fn ($a, $b) => (int) $b['attention'] <=> (int) $a['attention']); // stable enough: attention items first

        return [
            'attention' => array_slice($attention, 0, self::MAX_ATTENTION),
            'attention_more' => max(0, count($attention) - self::MAX_ATTENTION),
            'meanings' => array_slice($meanings, 0, self::MAX_MEANINGS),
            'meanings_more' => max(0, count($meanings) - self::MAX_MEANINGS),
            'body' => $this->body($companyId, $patientId, $patient),
            'all_clear' => $attention === [],
            'glossary' => ParameterGlossary::status(),
        ];
    }

    /** @param  array{key: string, en: string, ur: string}|null  $gloss @return array<string, mixed> */
    private function attentionItem(array $row, string $flag, ?array $gloss): array
    {
        $critical = str_starts_with($flag, 'critical');
        $numeric = $row['numeric'] ?? null;
        $low = $row['low'] ?? null;
        $high = $row['high'] ?? null;

        $direction = match (true) {
            str_ends_with($flag, 'low') || ($numeric !== null && $low !== null && $numeric < $low) => 'low',
            str_ends_with($flag, 'high') || ($numeric !== null && $high !== null && $numeric > $high) => 'high',
            default => 'other',
        };

        return [
            'name' => (string) $row['name'], 'value' => (string) $row['value'], 'unit' => (string) ($row['unit'] ?? ''), 'ref' => (string) ($row['ref'] ?? ''),
            'direction' => $direction, 'critical' => $critical, 'borderline' => $flag === 'borderline', 'meaning_en' => $gloss['en'] ?? null, 'meaning_ur' => $gloss['ur'] ?? null,
        ];
    }

    /**
     * BMI and BMR from recorded height / weight. Height may be up to 3 years old, weight up to 180 days (a weight measured long ago says little about today).
     * Adults only (18+): children need growth charts, which a laboratory report does not have, so nothing is calculated for them.
     *
     * @param  array{sex: string, dob: string, order_date: CarbonImmutable}  $patient
     * @return array<string, mixed>|null
     */
    private function body(string $companyId, string $patientId, array $patient): ?array
    {
        $at = $patient['order_date'];
        $height = DB::selectOne('SELECT height_cm, measured_at FROM patient_vitals WHERE company_id = ? AND patient_id = ? AND height_cm IS NOT NULL AND measured_at <= ? AND measured_at >= ? ORDER BY measured_at DESC LIMIT 1', [$companyId, $patientId, $at->addDay(), $at->subYears(3)]);
        $weight = DB::selectOne('SELECT weight_kg, measured_at FROM patient_vitals WHERE company_id = ? AND patient_id = ? AND weight_kg IS NOT NULL AND measured_at <= ? AND measured_at >= ? ORDER BY measured_at DESC LIMIT 1', [$companyId, $patientId, $at->addDay(), $at->subDays(180)]);

        if ($height === null || $weight === null) {
            return null; // never guessed
        }

        $age = CarbonImmutable::parse($patient['dob'])->diffInYears($at);

        if ($age < 18) {
            return ['adult' => false, 'height_cm' => (float) $height->height_cm, 'weight_kg' => (float) $weight->weight_kg, 'measured_on' => CarbonImmutable::parse($weight->measured_at)->format('d-M-Y')];
        }

        $h = (float) $height->height_cm;
        $w = (float) $weight->weight_kg;
        $bmi = round($w / (($h / 100) ** 2), 1);
        $category = match (true) {
            $bmi < 18.5 => 'underweight', $bmi < 25.0 => 'healthy', $bmi < 30.0 => 'overweight', default => 'obese',
        };
        $bmr = match ($patient['sex']) {
            'male' => 10 * $w + 6.25 * $h - 5 * $age + 5,
            'female' => 10 * $w + 6.25 * $h - 5 * $age - 161,
            default => null, // the formula has no neutral variant: not calculated
        };

        return [
            'adult' => true, 'height_cm' => $h, 'weight_kg' => $w, 'bmi' => $bmi, 'category' => $category, 'bmr' => $bmr === null ? null : (int) round($bmr),
            'measured_on' => CarbonImmutable::parse($weight->measured_at)->format('d-M-Y'),
        ];
    }
}
