<?php

namespace App\Support\Lab;

use Illuminate\Support\Facades\DB;

/**
 * Display-time SI/conventional conversion from the stored `unit_conversions` table (offline, no external data).
 * Stored results and ranges never change; only what is shown follows `companies.unit_system`.
 *   si_value = conventional_value * factor + offset
 */
final class UnitConverter
{
    /** @var array<string, array<string, object>> company id => lower(analyte_code).'|'.lower(conventional unit code) => row */
    private array $maps = [];

    /** @var array<string, string> */
    private array $systems = [];

    public function systemFor(string $companyId): string
    {
        return $this->systems[$companyId] ??= (string) (DB::table('companies')->where('id', $companyId)->value('unit_system') ?? 'conventional');
    }

    /**
     * Value and unit as the company wants to see them. Unknown analyte / unit pair, or a conventional-system company: returned unchanged.
     *
     * @return array{value: float|null, unit: string|null}
     */
    public function display(string $companyId, string $analyteCode, ?string $unit, float|string|null $value, ?string $system = null): array
    {
        $value = $value === null || $value === '' ? null : (float) $value;
        $row = $unit === null ? null : ($this->map($companyId)[mb_strtolower($analyteCode).'|'.mb_strtolower($unit)] ?? null);
        if (($system ?? $this->systemFor($companyId)) !== 'si' || $row === null) {
            return ['value' => $value, 'unit' => $unit];
        }

        return ['value' => $value === null ? null : $this->toSi($row, $value), 'unit' => $row->si_unit];
    }

    /**
     * Value of one analyte moved from one unit to another when unit_conversions defines the pair (conventional <-> SI, either direction).
     * Same unit (case-insensitive) returns the value; an undefined pair returns null so a chart can leave the point out instead of guessing.
     */
    public function convertBetween(string $companyId, string $analyteCode, ?string $from, ?string $to, float $value): ?float
    {
        $from = $from === null ? '' : mb_strtolower(trim($from));
        $to = $to === null ? '' : mb_strtolower(trim($to));

        if ($from === $to) {
            return $value;
        }

        $code = mb_strtolower($analyteCode);

        if (($row = $this->map($companyId)[$code.'|'.$from] ?? null) !== null && mb_strtolower((string) $row->si_unit) === $to) {
            return $this->toSi($row, $value);
        }

        if (($row = $this->map($companyId)[$code.'|'.$to] ?? null) !== null && mb_strtolower((string) $row->si_unit) === $from) {
            return $this->toConventional($row, $value);
        }

        return null;
    }

    /**
     * An earlier result as it may stand beside a newer one that is in $target. Same unit (or no unit stored): untouched. Another unit with a defined
     * conversion: converted. Another unit without one: no number to compare or plot, and the text carries its own unit ("180 mg/dL"), so two units are never
     * read as one scale.
     *
     * @param  object  $row  {value_numeric, value_text, unit, ...}
     */
    public function alongside(string $companyId, ?string $analyteCode, object $row, ?string $target, ?int $decimals = null): object
    {
        $from = trim((string) ($row->unit ?? ''));
        if ($row->value_numeric === null || $from === '' || mb_strtolower($from) === mb_strtolower(trim((string) $target))) {
            return $row;
        }

        $out = clone $row;
        $v = $this->convertBetween($companyId, (string) $analyteCode, $from, $target, (float) $row->value_numeric);
        if ($v === null) {
            $out->value_numeric = null;
            $out->value_text = ($row->value_text ?? (string) (float) $row->value_numeric).' '.$from;

            return $out;
        }

        $out->value_numeric = round($v, max(2, (int) $decimals));
        $out->value_text = (string) $out->value_numeric;
        $out->unit = $target;

        return $out;
    }

    /** Convert a SI value back to the conventional unit (e.g. an analyzer or user typing mmol/L). */
    public function toConventional(object $row, float $si): float
    {
        return ($si - (float) $row->offset_value) / (float) $row->factor;
    }

    public function toSi(object $row, float $conventional): float
    {
        $v = $conventional * (float) $row->factor + (float) $row->offset_value;

        return $row->si_decimals === null ? $v : round($v, (int) $row->si_decimals);
    }

    /** @return array<string, object> */
    private function map(string $companyId): array
    {
        if (! isset($this->maps[$companyId])) {
            $this->maps[$companyId] = [];
            foreach (DB::select(
                'SELECT uc.analyte_code, uc.factor, uc.offset_value, uc.si_decimals, cu.code AS conv_unit, su.code AS si_unit
                 FROM unit_conversions uc
                 JOIN units cu ON cu.company_id = uc.company_id AND cu.id = uc.conventional_unit_id
                 JOIN units su ON su.company_id = uc.company_id AND su.id = uc.si_unit_id
                 WHERE uc.company_id = ? AND uc.deleted_at IS NULL', [$companyId]) as $r) {
                $this->maps[$companyId][mb_strtolower($r->analyte_code).'|'.mb_strtolower($r->conv_unit)] = $r;
            }
        }

        return $this->maps[$companyId];
    }
}
