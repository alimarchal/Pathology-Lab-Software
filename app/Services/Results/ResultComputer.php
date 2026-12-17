<?php

namespace App\Services\Results;

use App\Exceptions\LabRuleViolation;
use App\Services\PreviousResultLookup;
use App\Support\Lab\FlagCalculator;
use App\Support\Lab\FormulaEngine;
use App\Support\Lab\FormulaException;
use App\Support\Lab\ReferenceRangeSelector;
use Carbon\CarbonImmutable;

/**
 * Pure computation for one test section: parse typed values, evaluate calculated parameters (safe formula engine),
 * pick the patient's reference range, flag (H/L/critical/abnormal, borderline) and delta against the previous released value.
 * Nothing is written here: the sheet "evaluate" endpoint (live flags) and the save path share this code.
 */
class ResultComputer
{
    public function __construct(private FormulaEngine $formulas) {}

    /**
     * @param  array<string, ?string>  $inputs  parameter_id => typed value (null/'' = blank). Missing key = keep what is stored.
     * @param  array<string, string>|null  $errors  when given, invalid entries are reported here (live preview) instead of throwing
     * @return array<string, array<string, mixed>> parameter_id => computed row (blank parameters are absent)
     */
    public function section(SheetContext $ctx, string $itemId, array $inputs, ?array &$errors = null): array
    {
        $item = $ctx->items[$itemId];
        $params = $ctx->paramsByTest[$item->test_id] ?? collect();
        $byCode = $params->where('kind', 'parameter')->keyBy(fn ($p) => mb_strtolower($p->code));

        $values = []; // code => numeric (for formulas)
        $rows = [];

        // 1) typed / stored values
        foreach ($params->where('kind', 'parameter')->where('result_type', '!=', 'formula') as $p) {
            $existing = $ctx->results[$ctx->key($itemId, $p->id)] ?? null;
            $raw = array_key_exists($p->id, $inputs) ? $inputs[$p->id] : ($existing?->value_text ?? ($existing?->value_numeric !== null ? (string) (float) $existing->value_numeric : null));
            $raw = $raw === null ? null : trim((string) $raw);
            if ($raw === null || $raw === '') {
                continue;
            }
            try {
                $row = $this->one($ctx, $p, $raw);
            } catch (LabRuleViolation $e) {
                if ($errors === null) {
                    throw $e;
                }
                $errors[$p->id] = $e->getMessage();

                continue;
            }
            $rows[$p->id] = $row;
            if ($row['value_numeric'] !== null) {
                $values[mb_strtolower($p->code)] = $row['value_numeric'];
            }
        }

        // 2) calculated parameters (a few passes so a formula may use another formula)
        $formulaParams = $params->where('kind', 'parameter')->where('result_type', 'formula');
        for ($pass = 0; $pass < 3 && $formulaParams->isNotEmpty(); $pass++) {
            foreach ($formulaParams as $p) {
                try {
                    $v = $this->formulas->evaluate((string) $p->formula, $values);
                } catch (FormulaException) {
                    $v = null; // a broken catalog formula never produces a number
                }
                if ($v === null) {
                    unset($rows[$p->id], $values[mb_strtolower($p->code)]);

                    continue;
                }
                $decimals = (int) ($p->decimals ?? 2);
                $rounded = round($v, $decimals);
                $values[mb_strtolower($p->code)] = $rounded;
                $rows[$p->id] = $this->one($ctx, $p, number_format($rounded, $decimals, '.', ''), true);
            }
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    public function one(SheetContext $ctx, object $p, string $raw, bool $calculated = false): array
    {
        $range = $ctx->ranges[$p->id] ?? null;
        $bounds = $range === null ? [] : [
            'low' => $this->f($range->low), 'high' => $this->f($range->high), 'critical_low' => $this->f($range->critical_low), 'critical_high' => $this->f($range->critical_high),
        ];

        $numeric = null;
        $flag = null;
        $borderline = false;
        $text = $raw;

        if ($p->result_type === 'option') {
            $opt = ($ctx->options[$p->id] ?? collect())->first(fn ($o) => mb_strtolower($o->label) === mb_strtolower($raw));
            if ($opt === null) {
                throw new LabRuleViolation("\"{$raw}\" is not a valid choice for {$p->name}.", 'invalid_option', 422, ['parameter_id' => $p->id]);
            }
            $text = $opt->label;
            $flag = $opt->is_abnormal ? 'abnormal' : 'normal';
        } elseif ($p->result_type === 'numeric' || $calculated) {
            $parsed = FlagCalculator::parse($raw);
            if ($parsed['numeric'] === null && ! $calculated) {
                throw new LabRuleViolation("\"{$raw}\" is not a valid number for {$p->name}.", 'invalid_number', 422, ['parameter_id' => $p->id]);
            }
            $numeric = $parsed['qualifier'] === null ? $parsed['numeric'] : null;
            if ($parsed['numeric'] !== null) {
                $flag = FlagCalculator::flag($parsed['numeric'], $bounds, $parsed['qualifier']);
                $borderline = $parsed['qualifier'] === null && FlagCalculator::borderline($parsed['numeric'], $bounds);
            }
        }

        $prev = $ctx->previous[$p->id] ?? null;
        $delta = $numeric !== null && $prev !== null ? PreviousResultLookup::deltaPercent($prev->value_numeric === null ? null : (float) $prev->value_numeric, $numeric) : null;

        return [
            'parameter_id' => $p->id, 'value_text' => mb_substr($text, 0, 2000), 'value_numeric' => $numeric, 'flag' => $flag, 'borderline' => $borderline,
            'unit' => $p->unit, 'calculated' => $calculated,
            'reference_range_id' => $range?->id, 'ref_low' => $bounds['low'] ?? null, 'ref_high' => $bounds['high'] ?? null,
            'ref_critical_low' => $bounds['critical_low'] ?? null, 'ref_critical_high' => $bounds['critical_high'] ?? null,
            'ref_text' => $range === null ? null : mb_substr((string) ReferenceRangeSelector::display($range), 0, 255),
            'delta_percent' => $delta, 'delta_flag' => PreviousResultLookup::exceedsDelta($delta), 'previous_result_id' => $prev?->result_id,
        ];
    }

    /**
     * The last (up to 5) approved values of one parameter for the sheet's patient, newest first, plus the direction of the change versus the
     * newest of them. The delta check itself still uses only the newest value (previous_result_id / delta_percent are unchanged).
     *
     * @return array{points: list<array<string, mixed>>, direction: ?string}
     */
    public function history(SheetContext $ctx, string $parameterId, ?float $current = null): array
    {
        $points = [];

        foreach ($ctx->history[$parameterId] ?? [] as $h) {
            $points[] = [
                'result_id' => $h->result_id, 'value' => $h->value_text ?? ($h->value_numeric === null ? null : (string) (float) $h->value_numeric),
                'numeric' => $h->value_numeric === null ? null : (float) $h->value_numeric, 'flag' => $h->flag, 'unit' => $h->unit,
                'date' => $h->at === null ? null : CarbonImmutable::parse($h->at)->toIso8601String(), 'order_no' => $h->order_no, 'branch' => $h->branch_name,
            ];
        }

        return ['points' => $points, 'direction' => self::direction($points[0]['numeric'] ?? null, $current)];
    }

    /** up | down | flat (within 1 %), null when either side is not numeric. */
    public static function direction(?float $previous, ?float $current): ?string
    {
        if ($previous === null || $current === null) {
            return null;
        }

        $tol = abs($previous) * 0.01;

        return match (true) {
            $current > $previous + $tol => 'up',
            $current < $previous - $tol => 'down',
            default => 'flat',
        };
    }

    private function f(mixed $v): ?float
    {
        return $v === null ? null : (float) $v;
    }
}
