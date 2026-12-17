<?php

namespace App\Support\Ai;

/** JSON schemas (version 1) the models must answer with. Enforced locally by JsonSchemaValidator, sent to providers that support it. */
final class AiSchemas
{
    public const DIRECTIONS = ['low', 'high', 'critical_low', 'critical_high', 'abnormal', 'normal'];

    public const URGENCIES = ['routine', 'soon', 'urgent', 'critical'];

    public const CLUSTERS = ['microcytic_anaemia', 'macrocytic_anaemia', 'normocytic_anaemia', 'infection_inflammation', 'dysglycaemia', 'liver_injury', 'cholestasis', 'renal_impairment', 'dyslipidaemia', 'thyroid_dysfunction', 'electrolyte_disturbance', 'coagulation_disorder', 'other', 'none'];

    /** @return array<string, mixed> */
    public static function pair(int $max = 1500): array
    {
        return ['type' => 'object', 'required' => ['en', 'ur'], 'properties' => [
            'en' => ['type' => 'string', 'minLength' => 1, 'maxLength' => $max],
            'ur' => ['type' => 'string', 'minLength' => 1, 'maxLength' => $max * 2],
        ]];
    }

    /** @return array<string, mixed> */
    public static function analysis(): array
    {
        $max = (int) config('ai.max_findings', 30);

        return ['type' => 'object', 'required' => ['summary_en', 'summary_ur', 'urgency', 'findings', 'also_consider', 'could_be_wrong'], 'properties' => [
            'summary_en' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000],
            'summary_ur' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4000],
            'urgency' => ['type' => 'string', 'enum' => self::URGENCIES],
            'urgency_text' => self::pair(400),
            'findings' => ['type' => 'array', 'maxItems' => $max, 'items' => ['type' => 'object', 'required' => ['direction', 'finding', 'cluster', 'certainty'], 'properties' => [
                'parameter_code' => ['type' => ['string', 'null'], 'maxLength' => 30],
                'direction' => ['type' => 'string', 'enum' => self::DIRECTIONS],
                'value' => ['type' => ['string', 'null'], 'maxLength' => 100],
                'finding' => self::pair(800),
                'evidence' => ['type' => ['string', 'null'], 'maxLength' => 600],
                'cluster' => ['type' => 'string', 'enum' => self::CLUSTERS],
                'urgency' => ['type' => 'string', 'enum' => self::URGENCIES],
                'certainty' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                'followup_test_codes' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string', 'maxLength' => 30]],
            ]]],
            'interpretations' => ['type' => 'array', 'maxItems' => 8, 'items' => ['type' => 'object', 'required' => ['text'], 'properties' => [
                'rank' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
                'text' => self::pair(600),
                'supporting_parameter_codes' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'string', 'maxLength' => 30]],
            ]]],
            'also_consider' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 12, 'items' => self::pair(500)],
            'could_be_wrong' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 12, 'items' => self::pair(500)],
            'follow_up' => ['type' => 'array', 'maxItems' => 15, 'items' => ['type' => 'object', 'required' => ['code'], 'properties' => [
                'code' => ['type' => 'string', 'maxLength' => 30],
                'reason' => self::pair(400),
            ]]],
        ]];
    }

    /** @return array<string, mixed> */
    public static function patientSummary(): array
    {
        return ['type' => 'object', 'required' => ['language', 'text'], 'properties' => [
            'language' => ['type' => 'string', 'enum' => ['en', 'ur']],
            'text' => ['type' => 'string', 'minLength' => 20, 'maxLength' => 2500],
        ]];
    }
}
