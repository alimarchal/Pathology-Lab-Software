<?php

namespace App\Services\Ai;

use App\Exceptions\LabRuleViolation;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Result\Result;
use App\Services\PreviousResultLookup;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Builds the ONLY thing that is ever sent to a model: age band + sex, scrubbed clinical note, results (code, name, value, unit, range, flag,
 * delta, and the last two earlier values with how many days before - never a date). No name, CNIC, phone, address, MRN, order number, dates or database ids. After building it asserts that no identifier of the
 * patient/order survived anywhere in the JSON; if one did, the request is refused (deidentification_failed).
 */
class AiPayloadBuilder
{
    public function __construct(private PhiScrubber $scrubber, private PreviousResultLookup $history) {}

    /**
     * @param  list<string>|null  $allowedDepartments  department ids; null = all departments
     */
    public function build(Order $order, ?OrderItem $only = null, ?array $allowedDepartments = null): DeidentifiedPayload
    {
        $order->loadMissing(['patient', 'referrer', 'corporateClient']);
        $patient = $order->patient;

        $items = OrderItem::query()->where('order_id', $order->getKey())->where('status', '<>', 'cancelled')
            ->when($only, fn ($q) => $q->whereKey($only->getKey()))
            ->with('test.department')->get();

        $results = Result::query()->whereIn('order_item_id', $items->modelKeys())
            ->whereIn('status', ['entered', 'verified', 'approved', 'amended'])
            ->where(fn ($q) => $q->whereNotNull('value_numeric')->orWhereNotNull('value_text'))
            ->with('parameter.unit')->get();

        $deny = array_values(array_filter([
            $patient->name, $patient->guardian_name, $patient->mrn, $patient->cnic, $patient->phone, $patient->email, $patient->address, $patient->city,
            $order->order_no, $order->referrer?->name, $order->corporateClient?->name,
        ], fn ($v) => is_string($v) && trim($v) !== ''));

        $byItem = $items->keyBy('id');
        $rows = [];
        $skippedDepartments = [];

        foreach ($results as $r) {
            $item = $byItem[$r->order_item_id] ?? null;
            $test = $item?->test;

            if ($test === null || $r->parameter === null) {
                continue;
            }

            if ($allowedDepartments !== null && ! in_array((string) $test->department_id, $allowedDepartments, true)) {
                $skippedDepartments[$test->department_id] = true;

                continue;
            }

            $rows[] = ['r' => $r, 'test' => $test];
        }

        if ($rows === []) {
            throw new LabRuleViolation($skippedDepartments !== [] ? 'AI analysis is not enabled for the departments of these results.' : 'There are no entered results to analyse yet.', $skippedDepartments !== [] ? 'department_not_allowed' : 'no_results', 422);
        }

        // codes are unique per test only: prefix the test code when two parameters of the order share one
        $counts = array_count_values(array_map(fn ($x) => strtoupper($x['r']->parameter->code), $rows));
        usort($rows, fn ($a, $b) => [$a['test']->code, $a['r']->parameter->sort_order, $a['r']->parameter->code] <=> [$b['test']->code, $b['r']->parameter->sort_order, $b['r']->parameter->code]);

        $earlier = $this->history->historyForPatient((string) $order->patient_id, array_values(array_unique(array_map(fn ($x) => (string) $x['r']->parameter_id, $rows))), (string) $order->getKey(), 2, $order->ordered_at, releasedOnly: true); // the same earlier values the printed report shows
        $out = [];
        $index = [];

        foreach ($rows as ['r' => $r, 'test' => $test]) {
            $base = strtoupper($r->parameter->code);
            $ref = $counts[$base] > 1 ? strtoupper($test->code).'.'.$base : $base;
            $numeric = $r->value_numeric !== null ? rtrim(rtrim((string) $r->value_numeric, '0'), '.') : null;
            $text = $r->value_text !== null ? $this->scrubber->scrub($r->value_text, $deny, 200) : null;

            $out[] = [
                'code' => $ref, 'name' => $r->parameter->name, 'test' => $test->code,
                'value' => $numeric ?? $text, 'unit' => $r->unit_snapshot ?? $r->parameter->unit?->code,
                'ref_low' => $this->num($r->ref_low), 'ref_high' => $this->num($r->ref_high),
                'critical_low' => $this->num($r->ref_critical_low), 'critical_high' => $this->num($r->ref_critical_high),
                'ref_text' => $r->ref_text !== null ? $this->scrubber->scrub($r->ref_text, $deny, 120) : null,
                'flag' => $r->flag, 'delta_percent' => $r->delta_percent !== null ? (float) $r->delta_percent : null, 'delta_flag' => (bool) $r->delta_flag,
                'previous' => $this->previous($earlier->get($r->parameter_id, []), $order, $deny),
            ];

            $index[$ref] = ['parameter_id' => $r->parameter_id, 'base_code' => $base, 'name' => $r->parameter->name, 'test_code' => $test->code, 'flag' => $r->flag, 'value_numeric' => $numeric, 'value_text' => $text, 'unit' => $r->unit_snapshot, 'delta_flag' => (bool) $r->delta_flag, 'is_critical' => (bool) $r->is_critical];
        }

        $data = [
            'patient' => ['age_band' => $this->ageBand($patient->dob, $order->ordered_at), 'sex' => $patient->sex, 'pregnant' => (bool) $patient->is_pregnant],
            'clinical_note' => ($note = $this->scrubber->scrub($order->clinical_notes, $deny, (int) config('ai.max_clinical_note_chars', 600))) !== '' ? $note : null,
            'results' => $out,
        ];

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) ?: '';

        // Leak assertion over what can carry free text (note, text values, range text) and the numbers; NOT over our own JSON keys and catalog
        // codes/names: a patient whose e-mail or address contains "test", "unit" or "value" must not block every analysis.
        $scan = json_encode([
            $data['clinical_note'],
            array_map(fn (array $r) => [$r['value'], $r['ref_text'], $r['ref_low'], $r['ref_high'], $r['critical_low'], $r['critical_high'], $r['delta_percent'], array_column($r['previous'], 'value')], $out),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) ?: '';

        if ($this->scrubber->leaks($scan, $deny) !== []) {
            throw new LabRuleViolation('The request was blocked because identifying text could not be removed safely.', 'deidentification_failed', 422);
        }

        $ordered = $items->map(fn ($i) => strtoupper((string) $i->test?->code))->filter()->unique()->values()->all();

        $departments = collect($rows)->map(fn ($x) => trim($x['test']->department?->code.' '.$x['test']->department?->name))->filter()->unique()->values()->all();

        return new DeidentifiedPayload($data, hash('sha256', $this->canonical($data)), $index, $ordered, Specialist::keyFor($departments));
    }

    /** Hash input: stable key order so the same results always give the same hash. */
    private function canonical(array $data): string
    {
        $sort = function (array $a) use (&$sort): array {
            if (! array_is_list($a)) {
                ksort($a);
            }

            return array_map(fn ($v) => is_array($v) ? $sort($v) : $v, $a);
        };

        return json_encode($sort($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) ?: '';
    }

    /**
     * Earlier released values, newest first: value, flag and whole days before this visit. The unit is sent with each value because a lab may have changed it.
     *
     * @param  list<object>  $rows
     * @param  list<string>  $deny
     * @return list<array{value: string, unit: ?string, flag: ?string, days_before: int}>
     */
    private function previous(array $rows, Order $order, array $deny): array
    {
        $out = [];

        foreach ($rows as $h) {
            $value = $h->value_numeric !== null ? $this->plain((string) $h->value_numeric) : $this->scrubber->scrub((string) $h->value_text, $deny, 200);

            if ($value !== '') {
                $out[] = ['value' => $value, 'unit' => $h->unit, 'flag' => $h->flag, 'days_before' => (int) CarbonImmutable::parse($h->ordered_at)->diffInDays($order->ordered_at)];
            }
        }

        return $out;
    }

    private function plain(string $n): string
    {
        return str_contains($n, '.') ? rtrim(rtrim($n, '0'), '.') : $n;
    }

    private function num(mixed $v): ?float
    {
        return $v === null ? null : (float) $v;
    }

    public function ageBand(?CarbonInterface $dob, ?CarbonInterface $at): string
    {
        if ($dob === null) {
            return 'unknown';
        }

        $at ??= now();
        $days = (int) $dob->diffInDays($at);
        $years = (int) $dob->diffInYears($at);

        return match (true) {
            $days < 29 => 'neonate (<1 month)',
            $years < 1 => 'infant (1-11 months)',
            $years < 5 => '1-4 years',
            $years < 13 => '5-12 years',
            $years < 18 => '13-17 years',
            $years >= 80 => '80+ years',
            default => (intdiv($years, 10) * 10).'-'.(intdiv($years, 10) * 10 + 9).' years',
        };
    }
}
