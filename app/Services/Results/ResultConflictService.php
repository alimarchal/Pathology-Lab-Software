<?php

namespace App\Services\Results;

use App\Exceptions\LabRuleViolation;
use App\Models\Result\Result;
use App\Models\Result\ResultConflict;
use App\Models\User;
use App\Services\Lab\LabAudit;
use App\Support\Lab\FlagCalculator;
use Illuminate\Support\Facades\DB;

/**
 * Manual vs machine (addendum 20 / 27). When a person's value and an instrument's value exist for the same parameter, BOTH are kept and shown
 * with source badges and a person chooses; the choice (who, when, which, why) is audited. The result row holds the manual value until then,
 * and a result with an open conflict cannot be verified or approved.
 */
class ResultConflictService
{
    public function __construct(private SheetLoader $loader, private ResultComputer $computer, private LabAudit $audit) {}

    /** The same reading typed and measured is no conflict (compared as numbers when both are numeric, else as trimmed text). */
    public function agrees(Result $result, string $machineValue): bool
    {
        $a = trim((string) $result->value_text);
        $b = trim($machineValue);
        if (is_numeric($a) && is_numeric($b)) {
            return abs((float) $a - (float) $b) < 1e-9;
        }

        return mb_strtolower($a) === mb_strtolower($b);
    }

    /** A machine value arrived for a parameter that already carries a person's value. Caller holds the transaction. */
    public function recordMachine(Result $result, string $machineValue, ?string $unit, ?string $flag, string $instrumentId, ?string $messageId, ?string $runId): ResultConflict
    {
        $open = ResultConflict::query()->where('result_id', $result->id)->where('status', 'pending')->lockForUpdate()->first();
        $data = ['machine_value' => mb_substr($machineValue, 0, 2000), 'machine_unit' => $unit, 'machine_flag' => $flag === null ? null : mb_substr($flag, 0, 20),
            'instrument_id' => $instrumentId, 'analyzer_message_id' => $messageId, 'run_id' => $runId === null ? null : mb_substr($runId, 0, 60)];

        if ($open !== null) {
            $open->forceFill($data)->save(); // a newer run replaces the pending machine candidate

            return $open;
        }

        return ResultConflict::query()->create($data + [
            'branch_id' => DB::table('order_items as oi')->forCompany()->join('orders as o', 'o.id', '=', 'oi.order_id')->where('oi.id', $result->order_item_id)->value('o.branch_id'),
            'result_id' => $result->id, 'order_item_id' => $result->order_item_id, 'parameter_id' => $result->parameter_id,
            'manual_value' => $result->value_text, 'status' => 'pending',
        ]);
    }

    /**
     * A person typed over an unverified machine value (called from ResultEntryService::save after the manual value is written).
     *
     * @param  array{value: ?string, unit: ?string, flag: ?string, instrument_id: string, message_id: ?string, run: ?string}  $machine  what the row held before
     */
    public function recordManualOverMachine(Result $result, array $machine): ResultConflict
    {
        return $this->recordMachine($result, (string) $machine['value'], $machine['unit'], $machine['flag'], $machine['instrument_id'], $machine['message_id'], $machine['run']);
    }

    /** @return array<string, ResultConflict> result_id => open conflict, for the given order items */
    public function openForItems(array $orderItemIds): array
    {
        if ($orderItemIds === []) {
            return [];
        }

        return ResultConflict::query()->whereIn('order_item_id', $orderItemIds)->where('status', 'pending')->get()->keyBy('result_id')->all();
    }

    /** @return list<string> result ids with an open conflict */
    public function openResultIds(array $resultIds): array
    {
        return $resultIds === [] ? [] : ResultConflict::query()->whereIn('result_id', $resultIds)->where('status', 'pending')->pluck('result_id')->all();
    }

    /** The person's decision. `machine` writes the instrument value into the result (source analyzer); `manual` keeps what was typed. */
    public function resolve(ResultConflict $conflict, string $choice, User $by, ?string $note = null): ResultConflict
    {
        if (! in_array($choice, ['manual', 'machine'], true)) {
            throw new LabRuleViolation('Choose manual or machine.', 'invalid_choice', 422);
        }

        return DB::transaction(function () use ($conflict, $choice, $by, $note) {
            $conflict = ResultConflict::query()->whereKey($conflict->id)->lockForUpdate()->firstOrFail();
            if ($conflict->status !== 'pending') {
                throw new LabRuleViolation('This conflict was already resolved.', 'already_resolved', 409);
            }
            $result = Result::query()->whereKey($conflict->result_id)->lockForUpdate()->firstOrFail();
            if (in_array($result->status, ['verified', 'approved', 'amended'], true)) {
                throw new LabRuleViolation('A verified or released result can only be changed through an amendment.', 'use_amend', 409);
            }
            $ctx = $this->loader->load((string) DB::table('order_items')->forCompany()->where('id', $result->order_item_id)->value('order_id'));
            $workflow = $ctx->workflow[$ctx->items[$result->order_item_id]->department_id] ?? null;
            if ($workflow !== null && ! $by->can($workflow['enter_permission'])) {
                throw new LabRuleViolation('You are not allowed to enter results for this department.', 'forbidden', 403);
            }

            $before = $result->value_text;
            if ($choice === 'machine') {
                $computed = $this->computer->section($ctx, $result->order_item_id, [$result->parameter_id => $conflict->machine_value]);
                $c = $computed[$result->parameter_id] ?? throw new LabRuleViolation('The machine value is not valid for this parameter.', 'invalid_value', 422);
                $result->forceFill([
                    'value_text' => $c['value_text'], 'value_numeric' => $c['value_numeric'], 'unit_snapshot' => $c['unit'], 'flag' => $c['flag'], 'reference_range_id' => $c['reference_range_id'],
                    'ref_low' => $c['ref_low'], 'ref_high' => $c['ref_high'], 'ref_critical_low' => $c['ref_critical_low'], 'ref_critical_high' => $c['ref_critical_high'], 'ref_text' => $c['ref_text'],
                    'delta_percent' => $c['delta_percent'], 'delta_flag' => $c['delta_flag'], 'previous_result_id' => $c['previous_result_id'],
                    'status' => 'entered', 'is_default_value' => false, 'entered_by' => $by->getKey(), 'entered_at' => now(),
                    'source' => 'analyzer', 'instrument_id' => $conflict->instrument_id, 'instrument_run_id' => $conflict->run_id, 'analyzer_message_id' => $conflict->analyzer_message_id,
                ])->save();
                // calculated siblings follow the chosen value
                foreach (($ctx->paramsByTest[$ctx->items[$result->order_item_id]->test_id] ?? collect())->where('result_type', 'formula') as $f) {
                    $row = $computed[$f->id] ?? null;
                    $pid = $f->id;
                    if ($row === null) {
                        continue;
                    }
                    Result::query()->where('order_item_id', $result->order_item_id)->where('parameter_id', $pid)->whereIn('status', ['draft', 'entered', 'pending'])
                        ->update(['value_text' => $row['value_text'], 'value_numeric' => $row['value_numeric'], 'flag' => $row['flag']]);
                }
            }

            $conflict->forceFill(['status' => 'resolved', 'choice' => $choice, 'resolved_by' => $by->getKey(), 'resolved_at' => now(), 'resolution_note' => $note === null ? null : mb_substr($note, 0, 500)])->save();
            $this->audit->custom((string) $conflict->company_id, $conflict->branch_id, 'result_conflict_resolved', 'result', $result->id, ['value' => $before, 'machine_value' => $conflict->machine_value],
                ['choice' => $choice, 'value' => $result->value_text, 'critical' => FlagCalculator::isCritical($result->flag)]);

            return $conflict;
        });
    }
}
