<?php

namespace App\Services\Results;

use App\Exceptions\LabRuleViolation;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\Catalog\ClinicalSignoffService;
use App\Services\Lab\LabAudit;
use App\Support\Lab\FlagCalculator;
use App\Support\Lab\LabSettings;
use App\Support\Lab\ReferenceRangeSelector;
use App\Support\Lab\UnitConverter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The ONE result sheet of an order: every ordered test as a section, prefilled with unit, patient-specific range, defaults and live flags. */
class ResultSheetService
{
    public function __construct(private SheetLoader $loader, private ResultComputer $computer, private LabAudit $audit, private UnitConverter $units) {}

    /** @return array<string, mixed> */
    public function load(Order|string $order, User $user): array
    {
        $ctx = $this->loader->load($order instanceof Order ? $order->id : $order) ?? throw new LabRuleViolation('Order not found.', 'not_found', 404);

        return $this->present($ctx, $user);
    }

    public function present(SheetContext $ctx, User $user): array
    {
        $sections = [];
        foreach ($ctx->items as $item) {
            $wf = $ctx->workflow[$item->department_id];
            $can = [
                'enter' => $user->can($wf['enter_permission']), 'verify' => $user->can($wf['verify_permission']), 'approve' => $user->can($wf['approve_permission']),
            ];
            $rows = [];
            foreach ($ctx->paramsByTest[$item->test_id] ?? [] as $p) {
                $rows[] = $p->kind === 'heading' ? ['parameter_id' => $p->id, 'kind' => 'heading', 'parent_id' => $p->parent_id, 'name' => $p->name] : $this->row($ctx, $item, $p, $can['enter']);
            }

            $sections[$item->department_id]['department_id'] = $item->department_id;
            $sections[$item->department_id]['department'] = $item->department;
            $sections[$item->department_id]['sections'][] = [
                'order_item_id' => $item->id, 'test' => ['id' => $item->test_id, 'code' => $item->code, 'name' => $item->name, 'kind' => $item->kind, 'method' => $item->method ?? null],
                'status' => $item->status, 'tat_due_at' => $item->tat_due_at, 'can' => $can, 'verify_first' => (bool) $wf['requires_verification'], 'narrative' => $item->kind !== 'lab', 'rows' => $rows,
            ];
        }

        $unreviewed = 0;
        foreach ($sections as $dept) {
            foreach ($dept['sections'] as $sec) {
                foreach ($sec['rows'] as $row) {
                    $unreviewed += ($row['reference']['unreviewed'] ?? false) ? 1 : 0;
                }
            }
        }

        return [
            // reference ranges in use that no clinician has signed off (the setting is read only when there is something to say)
            'range_review' => ['unreviewed' => $unreviewed, 'printed' => $unreviewed === 0 || (bool) LabSettings::get('reports.show_unreviewed_note', true), 'blocking' => $unreviewed > 0 && ClinicalSignoffService::blockEnabled()],
            'order' => ['id' => $ctx->order->id, 'order_no' => $ctx->order->order_no, 'status' => $ctx->order->status, 'priority' => $ctx->order->priority, 'ordered_at' => $ctx->order->ordered_at?->toIso8601String()],
            'patient' => ['id' => $ctx->order->patient_id, 'mrn' => $ctx->order->mrn, 'name' => $ctx->order->patient_name, 'dob' => $ctx->order->dob === null ? null : substr((string) $ctx->order->dob, 0, 10), 'sex' => $ctx->order->sex, 'age_days' => $ctx->ageDays, 'age' => self::ageLabel($ctx->ageDays), 'is_pregnant' => (bool) $ctx->order->is_pregnant],
            'unit_system' => $this->system($ctx),
            'departments' => array_values($sections),
        ];
    }

    /** Persist the prefilled qualitative defaults as `draft` rows (they stay drafts until "Confirm section"). */
    public function prefillDefaults(Order $order, User $user): int
    {
        return DB::transaction(function () use ($order, $user) {
            $ctx = $this->loader->load($order->id) ?? throw new LabRuleViolation('Order not found.', 'not_found', 404);
            $rows = [];

            foreach ($ctx->items as $item) {
                if ($item->kind !== 'lab' || ! $user->can($ctx->workflow[$item->department_id]['enter_permission'])) {
                    continue;
                }
                foreach ($ctx->paramsByTest[$item->test_id] ?? [] as $p) {
                    if ($p->kind !== 'parameter' || ! $p->allow_default || isset($ctx->results[$ctx->key($item->id, $p->id)]) || isset($ctx->skips[$ctx->key($item->id, $p->id)])) {
                        continue;
                    }
                    $c = $this->computer->one($ctx, $p, (string) $p->default_value);
                    $rows[] = $this->insertRow($ctx, $item->id, $c);
                }
            }

            if ($rows !== []) {
                DB::table('results')->insertOrIgnore($rows);
                $this->audit->custom((string) $order->company_id, $order->branch_id, 'results_prefilled', 'order', $order->id, null, ['count' => count($rows)]);
            }

            return count($rows);
        });
    }

    /**
     * Live preview while typing: nothing is saved. Returns flags, calculated values and delta for the typed values.
     *
     * @param  array<string, array<string, ?string>>  $inputs  order_item_id => [parameter_id => value]
     * @return array<string, mixed>
     */
    public function evaluate(Order $order, array $inputs): array
    {
        $ctx = $this->loader->load($order->id) ?? throw new LabRuleViolation('Order not found.', 'not_found', 404);
        $out = [];
        $errors = [];

        foreach ($inputs as $itemId => $values) {
            if (! $ctx->items->has($itemId)) {
                throw new LabRuleViolation('That test is not on this order.', 'unknown_item', 422, ['order_item_id' => $itemId]);
            }
            $itemErrors = [];
            foreach ($this->computer->section($ctx, $itemId, $values, $itemErrors) as $pid => $row) {
                $out[$itemId][$pid] = [
                    'value' => $row['value_text'], 'flag' => $row['flag'], 'borderline' => $row['borderline'], 'calculated' => $row['calculated'], 'unit' => $row['unit'],
                    'reference' => $row['ref_text'], 'delta_percent' => $row['delta_percent'], 'delta_flag' => $row['delta_flag'],
                    'critical' => FlagCalculator::isCritical($row['flag']),
                ];
            }
            $errors[$itemId] = $itemErrors;
        }

        return ['values' => $out, 'errors' => array_filter($errors)];
    }

    /** @return array<string, mixed> a results-table row for a draft default */
    public function insertRow(SheetContext $ctx, string $itemId, array $c, string $status = 'draft'): array
    {
        return [
            'id' => Str::uuid7()->toString(), 'company_id' => $ctx->order->company_id, 'order_item_id' => $itemId, 'parameter_id' => $c['parameter_id'],
            'value_text' => $c['value_text'], 'value_numeric' => $c['value_numeric'], 'unit_snapshot' => $c['unit'], 'flag' => $c['flag'], 'reference_range_id' => $c['reference_range_id'],
            'ref_low' => $c['ref_low'], 'ref_high' => $c['ref_high'], 'ref_critical_low' => $c['ref_critical_low'], 'ref_critical_high' => $c['ref_critical_high'], 'ref_text' => $c['ref_text'],
            'status' => $status, 'source' => 'manual', 'is_default_value' => true, 'delta_percent' => $c['delta_percent'], 'delta_flag' => $c['delta_flag'], 'previous_result_id' => $c['previous_result_id'],
            'created_at' => now(), 'updated_at' => now(),
        ];
    }

    /** @return array<string, mixed> */
    private function row(SheetContext $ctx, object $item, object $p, bool $canEnter): array
    {
        $r = $ctx->results[$ctx->key($item->id, $p->id)] ?? null;
        $range = $ctx->ranges[$p->id] ?? null;
        $prev = $ctx->previous[$p->id] ?? null;
        $editable = $canEnter && $p->result_type !== 'formula' && ($r === null || in_array($r->status, ['pending', 'draft', 'entered'], true));

        $hasSnapshot = $r !== null && ($r->ref_low !== null || $r->ref_high !== null || $r->ref_critical_low !== null || $r->ref_critical_high !== null);
        $src = $hasSnapshot ? $r : $range;
        $bounds = $src === null ? [] : [
            'low' => $this->f($hasSnapshot ? $r->ref_low : $range->low), 'high' => $this->f($hasSnapshot ? $r->ref_high : $range->high),
            'critical_low' => $this->f($hasSnapshot ? $r->ref_critical_low : $range->critical_low), 'critical_high' => $this->f($hasSnapshot ? $r->ref_critical_high : $range->critical_high),
        ];

        return [
            'parameter_id' => $p->id, 'kind' => 'parameter', 'parent_id' => $p->parent_id, 'code' => $p->code, 'name' => $p->name, 'unit' => $r?->unit_snapshot ?? $p->unit,
            'result_type' => $p->result_type, 'decimals' => $p->decimals, 'formula' => $p->formula, 'is_calculated' => $p->result_type === 'formula', 'is_reportable' => (bool) $p->is_reportable,
            'options' => $p->result_type === 'option' ? ($ctx->options[$p->id] ?? collect())->map(fn ($o) => ['label' => $o->label, 'abnormal' => (bool) $o->is_abnormal])->values()->all() : null,
            'reference' => $bounds + ['text' => $r?->ref_text ?? ($range === null ? null : ReferenceRangeSelector::display($range)), 'range_id' => $r?->reference_range_id ?? $range?->id,
                // numeric or calculated parameter with no numeric limit for this patient: nothing can be flagged until the lab enters a sourced range
                'needed' => in_array($p->result_type, ['numeric', 'formula'], true) && ($bounds['low'] ?? null) === null && ($bounds['high'] ?? null) === null,
                // the range in use is not clinically reviewed yet (Settings > Clinical sign-off): the verifier sees a marker on this row
                'unreviewed' => ($rid = $r?->reference_range_id ?? $range?->id) !== null && isset($ctx->unreviewedRangeIds[$rid])],
            'result' => $r === null ? null : [
                'id' => $r->id, 'status' => $r->status, 'value' => $r->value_text ?? ($r->value_numeric === null ? null : (string) (float) $r->value_numeric), 'flag' => $r->flag,
                'borderline' => $r->value_numeric !== null && FlagCalculator::borderline((float) $r->value_numeric, $bounds), 'critical' => (bool) $r->is_critical,
                'critical_called' => $r->critical_notified_at !== null, 'source' => $r->source, 'is_default' => (bool) $r->is_default_value, 'auto_verified' => (bool) ($r->auto_verified ?? false),
                'delta_percent' => $r->delta_percent === null ? null : (float) $r->delta_percent, 'delta_flag' => (bool) $r->delta_flag, 'remarks' => $r->remarks,
                'entered_by' => $r->entered_by, 'verified_by' => $r->verified_by, 'approved_by' => $r->approved_by,
            ],
            'default_value' => $r === null && $p->allow_default && ! isset($ctx->skips[$ctx->key($item->id, $p->id)]) ? $p->default_value : null,
            'previous' => $prev === null ? null : ['value' => $prev->value_text ?? ($prev->value_numeric === null ? null : (string) (float) $prev->value_numeric), 'flag' => $prev->flag, 'released_at' => $prev->released_at],
            // last 5 approved values (newest first, any branch of the company) for the compact trend column / sparkline
            'history' => $this->computer->history($ctx, $p->id, $r?->value_numeric === null ? null : (float) $r->value_numeric),
            'editable' => $editable,
            // switched off for this order line (only while no value exists: a machine / typed value always wins)
            'not_performed' => $r === null && isset($ctx->skips[$ctx->key($item->id, $p->id)]) ? ['reason' => $ctx->skips[$ctx->key($item->id, $p->id)]->reason, 'at' => $ctx->skips[$ctx->key($item->id, $p->id)]->skipped_at] : null,
            'units' => $this->unitView($ctx, $p->code, $r?->unit_snapshot ?? $p->unit, $r?->value_numeric, $bounds),
        ];
    }

    /** The unit system rides on the order query (no extra read per sheet). */
    private function system(SheetContext $ctx): string
    {
        return (string) ($ctx->order->unit_system ?? 'conventional');
    }

    /**
     * Both unit systems for one row (stored data is never changed; the stored value / unit / range are the "conventional" side). Rows without a
     * stored conversion factor (no SI pair, qualitative, formula-less text) are `convertible: false`. `display` is what the company's unit system shows.
     *
     * @param  array<string, float|null>  $bounds
     * @return array<string, mixed>
     */
    private function unitView(SheetContext $ctx, string $code, ?string $unit, mixed $value, array $bounds): array
    {
        $companyId = (string) $ctx->order->company_id;
        $system = $this->system($ctx);
        $stored = ['unit' => $unit, 'value' => $value === null ? null : (float) $value] + array_intersect_key($bounds, array_flip(['low', 'high', 'critical_low', 'critical_high']));
        $si = $this->units->display($companyId, $code, $unit, $value, 'si');

        if ($unit === null || $si['unit'] === $unit) {
            return ['system' => $system, 'convertible' => false, 'display' => $stored, 'conventional' => $stored, 'si' => null];
        }

        $conv = fn (mixed $v) => $v === null ? null : $this->units->display($companyId, $code, $unit, $v, 'si')['value'];
        $siSide = ['unit' => $si['unit'], 'value' => $si['value']] + array_map($conv, array_intersect_key($bounds, array_flip(['low', 'high', 'critical_low', 'critical_high'])));

        return ['system' => $system, 'convertible' => true, 'display' => $system === 'si' ? $siSide : $stored, 'conventional' => $stored, 'si' => $siSide];
    }

    public static function ageLabel(int $days): string
    {
        return match (true) {
            $days < 31 => "{$days}d",
            $days < 730 => intdiv($days, 30).'m',
            default => intdiv($days, 365).'y',
        };
    }

    private function f(mixed $v): ?float
    {
        return $v === null ? null : (float) $v;
    }
}
