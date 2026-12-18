<?php

namespace App\Services\Results;

use App\Events\Lab\ResultAmended;
use App\Exceptions\LabRuleViolation;
use App\Models\Order\Order;
use App\Models\Result\Result;
use App\Models\Result\ResultAmendment;
use App\Models\User;
use App\Notifications\CriticalResultNeedsCall;
use App\Notifications\ResultReadyAtProcessingBranch;
use App\Notifications\ResultReadyToApprove;
use App\Notifications\ResultReadyToVerify;
use App\Services\Catalog\ClinicalSignoffService;
use App\Services\Lab\LabAudit;
use App\Services\Lab\LabNotifier;
use App\Services\Lab\OrderStatusSync;
use App\Services\Reports\AutoFinalizeService;
use App\Support\Lab\FlagCalculator;
use App\Support\Lab\FormulaEngine;
use App\Support\Lab\LabSettings;
use App\Support\Lab\SystemUsers;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Result sheet write path: save draft / enter, confirm prefilled defaults, bulk "all normal", verify, approve (per department workflow +
 * permissions, configurable self-approval, critical-call gate), critical call log, amendments with reason, auto-verification.
 * Every public method is one DB transaction.
 */
class ResultEntryService
{
    public function __construct(
        private SheetLoader $loader, private ResultComputer $computer, private OrderStatusSync $status, private LabNotifier $notifier,
        private LabAudit $audit, private CurrentTenant $tenant, private FormulaEngine $formulas, private ResultConflictService $conflicts,
    ) {}

    /**
     * @param  list<array{order_item_id: string, parameter_id: string, value: ?string, remarks?: ?string}>  $entries
     * @param  'enter'|'draft'  $mode
     * @return array<string, mixed>
     */
    public function save(Order $order, User $by, array $entries, string $mode = 'enter'): array
    {
        return DB::transaction(function () use ($order, $by, $entries, $mode) {
            $order = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if ($order->status === 'cancelled') {
                throw new LabRuleViolation('This order was cancelled.', 'order_cancelled', 409);
            }
            $ctx = $this->loader->load($order->id);
            $byItem = collect($entries)->groupBy('order_item_id');
            $this->assertItemsEnterable($ctx, $byItem->keys()->all(), $by);

            $existing = Result::query()->whereIn('id', $ctx->results->pluck('id'))->lockForUpdate()->get()->keyBy('id');
            $samples = $this->sampleByItem($byItem->keys()->all());
            $written = [];
            $deleted = 0;
            $criticals = [];

            foreach ($byItem as $itemId => $rows) {
                $item = $ctx->items[$itemId];
                $params = ($ctx->paramsByTest[$item->test_id] ?? collect())->keyBy('id');
                $inputs = [];
                $remarks = [];
                foreach ($rows as $row) {
                    $p = $params[$row['parameter_id']] ?? throw new LabRuleViolation('That parameter does not belong to this test.', 'unknown_parameter', 422, ['parameter_id' => $row['parameter_id']]);
                    if ($p->kind !== 'parameter' || $p->result_type === 'formula') {
                        throw new LabRuleViolation("{$p->name} is calculated automatically.", 'calculated_parameter', 422, ['parameter_id' => $p->id]);
                    }
                    $inputs[$p->id] = $row['value'] ?? null;
                    $remarks[$p->id] = $row['remarks'] ?? null;
                    if (trim((string) ($row['value'] ?? '')) !== '' && isset($ctx->skips[$ctx->key($itemId, $p->id)])) {
                        DB::table('result_skips')->forCompany()->where('order_item_id', $itemId)->where('parameter_id', $p->id)->delete(); // a value always wins over "not performed"
                    }
                }

                $computed = $this->computer->section($ctx, $itemId, $inputs);
                $touched = array_fill_keys(array_keys($inputs), true);
                foreach ($params->where('result_type', 'formula') as $f) {
                    $touched[$f->id] = true;
                }

                foreach ($touched as $pid => $_) {
                    $key = $ctx->key($itemId, $pid);
                    $old = isset($ctx->results[$key]) ? $existing[$ctx->results[$key]->id] : null;
                    $c = $computed[$pid] ?? null;

                    if ($old !== null && in_array($old->status, ['verified', 'approved', 'amended'], true)) {
                        if ($c === null || $c['value_text'] !== $old->value_text) {
                            throw new LabRuleViolation('A verified or released result can only be changed through an amendment.', 'use_amend', 409, ['result_id' => $old->id]);
                        }

                        continue;
                    }
                    if ($c === null) { // blank input (or a calculation without all inputs): nothing to keep
                        if ($old !== null) {
                            $old->delete();
                            $deleted++;
                        }

                        continue;
                    }
                    if ($old !== null && $old->value_text === $c['value_text'] && $old->status !== 'draft' && ! $old->is_default_value && ($remarks[$pid] ?? $old->remarks) === $old->remarks) {
                        continue; // nothing changed
                    }

                    // a person types over an unverified machine value: keep the machine value as a pending conflict (chosen later, audited)
                    $machineBefore = $old !== null && $old->source === 'analyzer' && $old->instrument_id !== null && $old->value_text !== $c['value_text']
                        ? ['value' => $old->value_text, 'unit' => $old->unit_snapshot, 'flag' => $old->flag, 'instrument_id' => $old->instrument_id, 'message_id' => $old->analyzer_message_id, 'run' => $old->instrument_run_id] : null;
                    $status = $mode === 'enter' ? 'entered' : ($old?->status === 'entered' ? 'entered' : 'draft');
                    $result = $old ?? new Result;
                    $changedValue = $old === null || $old->value_text !== $c['value_text'];
                    $result->forceFill([
                        'order_item_id' => $itemId, 'parameter_id' => $pid, 'sample_id' => $samples[$itemId] ?? null,
                        'value_text' => $c['value_text'], 'value_numeric' => $c['value_numeric'], 'unit_snapshot' => $c['unit'], 'flag' => $c['flag'],
                        'reference_range_id' => $c['reference_range_id'], 'ref_low' => $c['ref_low'], 'ref_high' => $c['ref_high'],
                        'ref_critical_low' => $c['ref_critical_low'], 'ref_critical_high' => $c['ref_critical_high'], 'ref_text' => $c['ref_text'],
                        'delta_percent' => $c['delta_percent'], 'delta_flag' => $c['delta_flag'], 'previous_result_id' => $c['previous_result_id'],
                        'remarks' => array_key_exists($pid, $remarks) ? $remarks[$pid] : $old?->remarks,
                        'status' => $status, 'is_default_value' => false,
                        'entered_by' => $by->getKey(), 'entered_at' => now(),
                    ]);
                    if ($changedValue || $old->source === null) {
                        $result->forceFill(['source' => 'manual', 'instrument_id' => null, 'instrument_run_id' => null, 'analyzer_message_id' => null]);
                    }
                    $result->save();
                    if ($machineBefore !== null) {
                        $this->conflicts->recordManualOverMachine($result, $machineBefore);
                    }
                    $written[] = $result;

                    if ($mode === 'enter' && FlagCalculator::isCritical($c['flag']) && ($old === null || ! FlagCalculator::isCritical($old->flag) || $changedValue)) {
                        $criticals[] = [$result->id, $params[$pid]->name];
                    }
                }
            }

            $this->refreshItems($byItem->keys()->all());
            $this->status->refresh($order->id);

            foreach ($criticals as [$rid, $name]) {
                $this->notifier->toPermission('results.notify_critical', new CriticalResultNeedsCall($rid, $order->id, $name), $order->branch_id);
            }
            if ($mode === 'enter' && $written !== []) {
                $this->notifyReady($ctx, $order, $byItem->keys()->all(), count($written), $by);
            }
            $this->audit->custom((string) $order->company_id, $order->branch_id, 'results_'.($mode === 'enter' ? 'entered' : 'drafted'), 'order', $order->id, null, ['count' => count($written), 'deleted' => $deleted]);

            return [
                'saved' => count($written), 'deleted' => $deleted, 'order_status' => $order->fresh()->status,
                'results' => collect($written)->map(fn (Result $r) => ['id' => $r->id, 'order_item_id' => $r->order_item_id, 'parameter_id' => $r->parameter_id, 'status' => $r->status, 'value' => $r->value_text, 'flag' => $r->flag, 'critical' => FlagCalculator::isCritical($r->flag), 'delta_flag' => (bool) $r->delta_flag])->all(),
            ];
        });
    }

    /**
     * Switch one parameter off for THIS order line ("not performed", with a reason) or back on. A skipped parameter has no result row: it is left out of
     * the entry counters, never prefilled, never blocks verification / approval and never prints. A draft or entered value is discarded (the
     * technician chose "not performed"); a verified / released value can only change through an amendment.
     *
     * @return array{not_performed: bool, discarded: bool}
     */
    public function setNotPerformed(Order $order, string $itemId, string $parameterId, bool $skip, ?string $reason, User $by): array
    {
        return DB::transaction(function () use ($order, $itemId, $parameterId, $skip, $reason, $by) {
            $this->lockOrder($order);
            $ctx = $this->loader->load($order->id);
            $this->assertItemsEnterable($ctx, [$itemId], $by);
            $p = ($ctx->paramsByTest[$ctx->items[$itemId]->test_id] ?? collect())->firstWhere('id', $parameterId);
            if ($p === null || $p->kind !== 'parameter') {
                throw new LabRuleViolation('That parameter does not belong to this test.', 'unknown_parameter', 422, ['parameter_id' => $parameterId]);
            }
            $key = $ctx->key($itemId, $parameterId);

            if (! $skip) {
                DB::table('result_skips')->where('company_id', $order->company_id)->where('order_item_id', $itemId)->where('parameter_id', $parameterId)->delete();
                $this->audit->custom((string) $order->company_id, $order->branch_id, 'result_parameter_restored', 'order', $order->id, null, ['order_item_id' => $itemId, 'parameter_id' => $parameterId]);

                return ['not_performed' => false, 'discarded' => false];
            }

            $reason = trim((string) $reason);
            if ($reason === '') {
                throw new LabRuleViolation('Say why this was not performed.', 'reason_required', 422);
            }
            $discarded = false;
            $old = isset($ctx->results[$key]) ? Result::query()->lockForUpdate()->find($ctx->results[$key]->id) : null;
            if ($old !== null) {
                if (in_array($old->status, ['verified', 'approved', 'amended'], true)) {
                    throw new LabRuleViolation('A verified or released result can only be changed through an amendment.', 'use_amend', 409, ['result_id' => $old->id]);
                }
                $old->delete();
                $discarded = true;
            }
            DB::table('result_skips')->upsert([[
                'id' => (string) Str::uuid7(), 'company_id' => $order->company_id, 'order_item_id' => $itemId, 'parameter_id' => $parameterId,
                'reason' => mb_substr($reason, 0, 200), 'skipped_by' => $by->getKey(), 'skipped_at' => now(),
            ]], ['order_item_id', 'parameter_id'], ['reason', 'skipped_by', 'skipped_at']);

            $this->refreshItems([$itemId]);
            $this->status->refresh($order->id);
            $this->audit->custom((string) $order->company_id, $order->branch_id, 'result_parameter_not_performed', 'order', $order->id, null, ['order_item_id' => $itemId, 'parameter_id' => $parameterId, 'reason' => $reason, 'discarded' => $discarded]);

            return ['not_performed' => true, 'discarded' => $discarded];
        });
    }

    /** "Confirm section": the technician has looked at the prefilled defaults of one test and takes responsibility for them (draft -> entered). */
    public function confirmSection(Order $order, string $itemId, User $by): int
    {
        return DB::transaction(function () use ($order, $itemId, $by) {
            $this->lockOrder($order);
            $dept = $this->enterableItemDepartment($order, $itemId, $by);

            $drafts = Result::query()->where('order_item_id', $itemId)->where('status', 'draft')->where('is_default_value', true)->lockForUpdate()->get();
            foreach ($drafts as $r) {
                $r->confirmDefaults($by);
            }
            $this->refreshItems([$itemId]);
            $this->status->refresh($order->id);
            $this->audit->custom((string) $order->company_id, $order->branch_id, 'results_section_confirmed', 'order', $order->id, null, ['order_item_id' => $itemId, 'count' => $drafts->count(), 'department' => $dept]);

            return $drafts->count();
        });
    }

    /** Bulk "all normal" for a qualitative section: every parameter with a default that has no typed value yet is entered with its default. */
    public function allNormal(Order $order, string $itemId, User $by): int
    {
        return DB::transaction(function () use ($order, $itemId, $by) {
            $this->lockOrder($order);
            $ctx = $this->loader->load($order->id);
            $this->assertItemsEnterable($ctx, [$itemId], $by);
            $item = $ctx->items[$itemId];
            $count = 0;

            foreach ($ctx->paramsByTest[$item->test_id] ?? [] as $p) {
                if ($p->kind !== 'parameter' || ! $p->allow_default || isset($ctx->skips[$ctx->key($itemId, $p->id)])) {
                    continue;
                }
                $old = isset($ctx->results[$ctx->key($itemId, $p->id)]) ? Result::query()->lockForUpdate()->find($ctx->results[$ctx->key($itemId, $p->id)]->id) : null;
                if ($old !== null && ! ($old->status === 'draft' && $old->is_default_value)) {
                    continue; // a typed/entered value is never overwritten
                }
                if ($old !== null) {
                    $old->confirmDefaults($by);
                } else {
                    $c = $this->computer->one($ctx, $p, (string) $p->default_value);
                    (new Result)->forceFill([
                        'order_item_id' => $itemId, 'parameter_id' => $p->id, 'value_text' => $c['value_text'], 'value_numeric' => $c['value_numeric'], 'unit_snapshot' => $c['unit'], 'flag' => $c['flag'],
                        'reference_range_id' => $c['reference_range_id'], 'ref_low' => $c['ref_low'], 'ref_high' => $c['ref_high'], 'ref_critical_low' => $c['ref_critical_low'],
                        'ref_critical_high' => $c['ref_critical_high'], 'ref_text' => $c['ref_text'], 'status' => 'entered', 'source' => 'manual', 'is_default_value' => true,
                        'entered_by' => $by->getKey(), 'entered_at' => now(), 'defaults_confirmed_by' => $by->getKey(), 'defaults_confirmed_at' => now(),
                    ])->save();
                }
                $count++;
            }

            $this->refreshItems([$itemId]);
            $this->status->refresh($order->id);

            return $count;
        });
    }

    /**
     * @param  array{result_ids?: list<string>, order_item_ids?: list<string>, department_id?: string}  $filter
     * @return array{verified: int, skipped: list<array{result_id: string, reason: string}>}
     */
    public function verify(Order $order, User $by, array $filter = []): array
    {
        return DB::transaction(function () use ($order, $by, $filter) {
            $this->lockOrder($order);
            $ctx = $this->loader->load($order->id);
            $targets = $this->select($ctx, $filter, ['entered'])->all();
            $open = array_flip($this->conflicts->openResultIds(array_map(fn ($t) => $t->id, $targets)));
            $done = 0;
            $skipped = [];
            $itemIds = [];

            foreach ($targets as $r) {
                $wf = $ctx->workflow[$ctx->items[$r->order_item_id]->department_id];
                $why = match (true) {
                    ! $by->can($wf['verify_permission']) => 'forbidden',
                    isset($open[$r->id]) => 'conflict_pending',
                    ! $wf['requires_verification'] => 'verification_not_required',
                    $r->entered_by === $by->getKey() && ! $wf['allow_self_verification'] => 'self_verification',
                    default => null,
                };
                if ($why !== null) {
                    $skipped[] = ['result_id' => $r->id, 'reason' => $why];

                    continue;
                }
                $r->markVerified($by);
                $itemIds[$r->order_item_id] = true;
                $done++;
            }

            $this->failIfNothingDone($done, $skipped, $targets);
            $this->refreshItems(array_keys($itemIds));
            $this->status->refresh($order->id);
            if ($done > 0) {
                $this->notifier->toPermission('results.approve', new ResultReadyToApprove($order->id, $order->order_no, $done), $order->branch_id, [$by->getKey()]);
            }
            $this->audit->custom((string) $order->company_id, $order->branch_id, 'results_verified', 'order', $order->id, null, ['count' => $done, 'skipped' => count($skipped)]);

            return ['verified' => $done, 'skipped' => $skipped];
        });
    }

    /**
     * Final sign-off. Needs the department's approve permission; the approver may not be the person who entered/verified unless
     * `results.allow_self_approval` is on; critical values need a logged call first.
     *
     * @return array{approved: int, skipped: list<array{result_id: string, reason: string}>}
     */
    public function approve(Order $order, User $by, array $filter = []): array
    {
        return DB::transaction(function () use ($order, $by, $filter) {
            $this->lockOrder($order);
            $ctx = $this->loader->load($order->id);
            $targets = $this->select($ctx, $filter, ['entered', 'verified'])->all();
            $open = array_flip($this->conflicts->openResultIds(array_map(fn ($t) => $t->id, $targets)));
            $selfOk = WorkflowResolver::allowSelfApproval();
            $done = 0;
            $skipped = [];
            $itemIds = [];

            // Clinical sign-off: with "Block approval while ranges are unreviewed" on, nothing is approved while a result of this batch uses an unreviewed
            // range (reference or critical limits); the 422 names the parameters. Off by default; the installer turns it on for production labs.
            if (ClinicalSignoffService::blockEnabled()) {
                $mine = array_values(array_filter($targets, fn ($t) => $by->can($ctx->workflow[$ctx->items[$t->order_item_id]->department_id]['approve_permission'])));
                $hits = app(ClinicalSignoffService::class)->unreviewedForResults((string) $order->company_id, array_map(fn ($t) => $t->id, $mine));
                if ($hits !== []) {
                    ClinicalSignoffService::refuse($hits, 'approve these results');
                }
            }

            foreach ($targets as $r) {
                $wf = $ctx->workflow[$ctx->items[$r->order_item_id]->department_id];
                $why = match (true) {
                    ! $by->can($wf['approve_permission']) => 'forbidden',
                    isset($open[$r->id]) => 'conflict_pending',
                    $r->status === 'entered' && $wf['requires_verification'] => 'not_verified',
                    ! $selfOk && $r->entered_by === $by->getKey() => 'self_approval',
                    $r->is_critical && $r->critical_notified_at === null => 'critical_call_required',
                    default => null,
                };
                if ($why !== null) {
                    $skipped[] = ['result_id' => $r->id, 'reason' => $why];

                    continue;
                }
                if ($r->status === 'entered') { // department without a verification step: the approver verifies in the same act
                    $r->forceFill(['verified_by' => $by->getKey(), 'verified_at' => now(), 'status' => 'verified'])->save();
                }
                $r->markApproved($by);
                $itemIds[$r->order_item_id] = true;
                $done++;
            }

            $this->failIfNothingDone($done, $skipped, $targets);
            $this->refreshItems(array_keys($itemIds));
            $this->status->refresh($order->id);
            $this->audit->custom((string) $order->company_id, $order->branch_id, 'results_approved', 'order', $order->id, null, ['count' => $done, 'skipped' => count($skipped)]);
            app(AutoFinalizeService::class)->afterApproval($order, $by);

            return ['approved' => $done, 'skipped' => $skipped];
        });
    }

    /** Documented phone call for a critical value (who called, whom, when, read-back). Required before the result can be approved. */
    public function logCriticalCall(Result $result, User $by, string $calledTo, string $role, bool $readBack, ?string $contact = null, ?string $notes = null): Result
    {
        if (! $by->can('results.notify_critical')) {
            throw new LabRuleViolation('You are not allowed to log critical calls.', 'forbidden', 403);
        }

        return DB::transaction(function () use ($result, $by, $calledTo, $role, $readBack, $contact, $notes) {
            $result = Result::query()->whereKey($result->getKey())->lockForUpdate()->firstOrFail();
            if (! $result->is_critical) {
                throw new LabRuleViolation('This result is not critical.', 'not_critical');
            }
            try {
                return $result->markCriticalNotified($by, $calledTo, $role, $readBack, $contact, $notes);
            } catch (\InvalidArgumentException $e) {
                throw new LabRuleViolation($e->getMessage(), 'read_back_required');
            }
        });
    }

    /**
     * Correct a released result. The old value stays in result_amendments (with reason, who, when); the result becomes `amended`,
     * dependent calculated values are recomputed, and ResultAmended is fired so the report is re-issued as a new "Amended" version.
     *
     * @param  array{called_to_name: string, called_to_role: string, read_back_confirmed: bool, contact?: ?string, notes?: ?string}|null  $criticalCall
     */
    public function amend(Result $result, User $by, string $newValue, string $reason, ?array $criticalCall = null): ResultAmendment
    {
        if (! $by->can(WorkflowResolver::scopeOfItem((string) $result->order_item_id).'.amend')) {
            throw new LabRuleViolation('You are not allowed to amend results.', 'forbidden', 403);
        }
        if (trim($reason) === '') {
            throw new LabRuleViolation('A reason is required to amend a result.', 'reason_required');
        }

        return DB::transaction(function () use ($result, $by, $newValue, $reason, $criticalCall) {
            $result = Result::query()->whereKey($result->getKey())->lockForUpdate()->firstOrFail();
            if (! in_array($result->status, ['approved', 'amended'], true)) {
                throw new LabRuleViolation("Only a released result can be amended, this one is {$result->status}.", 'not_released', 409);
            }

            $param = DB::table('test_parameters')->forCompany()->where('id', $result->parameter_id)->first(['id', 'test_id', 'code', 'name', 'result_type', 'decimals', 'formula']);
            if ($param->result_type === 'formula') {
                throw new LabRuleViolation('Amend the measured values; calculated values follow automatically.', 'calculated_parameter');
            }

            $amendment = $this->applyAmendment($result, $param, $newValue, $reason, $by, $criticalCall);

            // recompute calculated parameters of the same test that use this value
            $item = DB::table('order_items')->forCompany()->where('id', $result->order_item_id)->first(['id', 'order_id']);
            $siblings = DB::table('results as r')->forCompany()->join('test_parameters as tp', 'tp.id', '=', 'r.parameter_id')->where('r.order_item_id', $result->order_item_id)
                ->get(['r.id', 'r.value_numeric', 'tp.code', 'tp.result_type', 'tp.formula', 'tp.decimals', 'tp.id as pid', 'tp.name', 'r.status']);
            $values = [];
            foreach ($siblings as $s) {
                $values[mb_strtolower($s->code)] = $s->id === $result->id ? $amendment->new_value_numeric : $s->value_numeric;
            }
            foreach ($siblings->where('result_type', 'formula') as $f) {
                if (! in_array($f->status, ['approved', 'amended'], true) || ! in_array(mb_strtolower($param->code), array_map('mb_strtolower', $this->formulas->placeholders($f->formula)), true)) {
                    continue;
                }
                $v = $this->formulas->evaluate($f->formula, $values);
                if ($v !== null) {
                    $calc = Result::query()->lockForUpdate()->find($f->id);
                    $fp = (object) ['id' => $f->pid, 'result_type' => 'formula', 'decimals' => $f->decimals, 'code' => $f->code, 'name' => $f->name];
                    $this->applyAmendment($calc, $fp, number_format(round($v, (int) ($f->decimals ?? 2)), (int) ($f->decimals ?? 2), '.', ''), 'Recalculated after amending '.$param->name.': '.$reason, $by, null);
                    $values[mb_strtolower($f->code)] = round($v, (int) ($f->decimals ?? 2));
                }
            }

            event(new ResultAmended($item->order_id, $item->id, $result->id, $amendment->id, $reason));

            return $amendment;
        });
    }

    /** Second signature on an amendment that was not self-approvable (stamp only: the amendment row itself stays append-only). */
    public function approveAmendment(ResultAmendment $amendment, User $by): ResultAmendment
    {
        $itemId = (string) DB::table('result_amendments as ra')->forCompany()->join('results as r', 'r.id', '=', 'ra.result_id')->where('ra.id', $amendment->id)->value('r.order_item_id');
        if (! $by->can(WorkflowResolver::scopeOfItem($itemId).'.approve')) {
            throw new LabRuleViolation('You are not allowed to approve amendments.', 'forbidden', 403);
        }

        return DB::transaction(function () use ($amendment, $by) {
            $row = DB::table('result_amendments')->where('id', $amendment->id)->lockForUpdate()->first();
            if ($row->approved_by !== null) {
                throw new LabRuleViolation('This amendment is already approved.', 'already_approved', 409);
            }
            if ($row->amended_by === $by->getKey() && ! WorkflowResolver::allowSelfApproval()) {
                throw new LabRuleViolation('The amendment must be approved by someone else.', 'self_approval', 403);
            }
            DB::table('result_amendments')->forCompany()->where('id', $amendment->id)->update(['approved_by' => $by->getKey(), 'approved_at' => now()]);
            $this->audit->custom((string) $row->company_id, null, 'result_amendment_approved', 'result_amendment', $amendment->id, null, ['approved_by' => $by->getKey()]);

            return $amendment->refresh();
        });
    }

    /**
     * Auto-verify rules (off by default, per department): only analyzer values that are normal, not critical, not delta-flagged and
     * inside the rule limits are verified without a human. Approval always stays human.
     *
     * @param  list<string>  $resultIds
     */
    public function autoVerify(array $resultIds): int
    {
        if ($resultIds === []) {
            return 0;
        }
        $company = (string) $this->tenant->companyId();
        $results = Result::query()->whereIn('id', $resultIds)->where('status', 'entered')->where('source', 'analyzer')->lockForUpdate()->get();
        if ($results->isEmpty()) {
            return 0;
        }

        $meta = DB::table('order_items as oi')->forCompany()->join('tests as t', 't.id', '=', 'oi.test_id')->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->whereIn('oi.id', $results->pluck('order_item_id')->unique())->get(['oi.id', 't.department_id', 'o.branch_id', 'o.id as order_id'])->keyBy('id');
        $first = $meta->first();
        $workflow = app(WorkflowResolver::class)->forDepartments($company, $first->branch_id, $meta->pluck('department_id')->unique()->values()->all());
        $codes = DB::table('test_parameters')->forCompany()->whereIn('id', $results->pluck('parameter_id'))->pluck('code', 'id');
        $system = User::query()->find(SystemUsers::analyzer($company));

        $done = 0;
        foreach ($results as $r) {
            $wf = $workflow[$meta[$r->order_item_id]->department_id];
            $rules = $wf['auto_verify_rules'];
            if (! $wf['auto_verify_enabled'] || ! $wf['requires_verification'] || $r->flag !== 'normal' || $r->delta_flag || $r->is_critical) {
                continue;
            }
            if (isset($rules['max_delta_percent']) && $r->delta_percent !== null && abs((float) $r->delta_percent) > (float) $rules['max_delta_percent']) {
                continue;
            }
            if (in_array($codes[$r->parameter_id] ?? '', $rules['exclude_parameter_codes'] ?? [], true)) {
                continue;
            }
            $r->forceFill(['auto_verified' => true])->markVerified($system);
            $done++;
        }

        return $done;
    }

    // ------------------------------------------------------------------ internals

    private function applyAmendment(Result $result, object $param, string $newValue, string $reason, User $by, ?array $criticalCall): ResultAmendment
    {
        $raw = trim($newValue);
        $numeric = null;
        $flag = null;
        $text = $raw;

        if ($param->result_type === 'option') {
            $opt = DB::table('parameter_options')->forCompany()->where('parameter_id', $param->id)->whereRaw('lower(label) = ?', [mb_strtolower($raw)])->first();
            if ($opt === null) {
                throw new LabRuleViolation('That is not a valid choice for this parameter.', 'invalid_option');
            }
            $text = $opt->label;
            $flag = $opt->is_abnormal ? 'abnormal' : 'normal';
        } elseif (in_array($param->result_type, ['numeric', 'formula'], true)) {
            $parsed = FlagCalculator::parse($raw);
            $numeric = $parsed['qualifier'] === null ? $parsed['numeric'] : null;
            $flag = $parsed['numeric'] === null ? null : FlagCalculator::flag($parsed['numeric'], [
                'low' => $this->f($result->ref_low), 'high' => $this->f($result->ref_high), 'critical_low' => $this->f($result->ref_critical_low), 'critical_high' => $this->f($result->ref_critical_high),
            ], $parsed['qualifier']);
        }
        if ($text === '') {
            throw new LabRuleViolation('The corrected value cannot be blank.', 'value_required');
        }

        // A corrected value that is critical needs its own documented, read-back call BEFORE the row can be saved (DB rule). A call logged for the
        // ORIGINAL value never covers a different value or direction: only an amendment to the very same critical value keeps the existing call.
        if (FlagCalculator::isCritical($flag) && ! $this->existingCallCovers($result, $flag, $numeric, $text)) {
            if ($criticalCall === null) {
                throw new LabRuleViolation('The corrected value is critical: document a new phone call (read-back of the corrected value) first.', 'critical_call_required');
            }
            if (! ($criticalCall['read_back_confirmed'] ?? false)) {
                throw new LabRuleViolation('The recipient must read the critical value back.', 'read_back_required');
            }
            $tag = ' [amended value: '.mb_substr($text, 0, 60).']';   // the log says which value was read back
            $note = mb_substr(trim((string) ($criticalCall['notes'] ?? '')), 0, 500 - mb_strlen($tag));
            $result->markCriticalNotified($by, $criticalCall['called_to_name'], $criticalCall['called_to_role'], true, $criticalCall['contact'] ?? null, trim($note.$tag));
        }

        $originalApprover = $result->approved_by;
        $amendment = ResultAmendment::create([
            'result_id' => $result->id, 'old_value_text' => $result->value_text, 'old_value_numeric' => $result->value_numeric, 'old_flag' => $result->flag,
            'new_value_text' => $text, 'new_value_numeric' => $numeric, 'new_flag' => $flag, 'reason' => mb_substr($reason, 0, 500),
            'amended_by' => $by->getKey(), 'amended_at' => now(),
        ]);

        $result->forceFill(['value_text' => mb_substr($text, 0, 2000), 'value_numeric' => $numeric, 'flag' => $flag])->markAmended();

        // self-approvable when the amender may approve and is not the original approver (or self-approval is enabled)
        if ($by->can(WorkflowResolver::scopeOfItem((string) $result->order_item_id).'.approve') && ($originalApprover !== $by->getKey() || WorkflowResolver::allowSelfApproval())) {
            DB::table('result_amendments')->forCompany()->where('id', $amendment->id)->update(['approved_by' => $by->getKey(), 'approved_at' => now()]);
        }

        return $amendment->refresh();
    }

    /** True when the call already logged for this result still covers the (new) critical value: same flag/direction and same value as the one that was called. */
    private function existingCallCovers(Result $result, ?string $newFlag, ?float $newNumeric, string $newText): bool
    {
        if ($result->critical_notified_at === null || ! FlagCalculator::isCritical($result->flag) || $result->flag !== $newFlag) {
            return false;
        }
        if ($newNumeric !== null && $result->value_numeric !== null) {
            return abs((float) $result->value_numeric - $newNumeric) < 1e-9;
        }

        return mb_strtolower(trim((string) $result->value_text)) === mb_strtolower(trim($newText));
    }

    /** @return Collection<int, Result> */
    private function select(SheetContext $ctx, array $filter, array $statuses): Collection
    {
        $ids = $ctx->results->filter(function ($r) use ($ctx, $filter, $statuses) {
            if (! in_array($r->status, $statuses, true) || ! $ctx->items->has($r->order_item_id)) {
                return false;
            }
            if (! empty($filter['result_ids']) && ! in_array($r->id, $filter['result_ids'], true)) {
                return false;
            }
            if (! empty($filter['order_item_ids']) && ! in_array($r->order_item_id, $filter['order_item_ids'], true)) {
                return false;
            }

            return empty($filter['department_id']) || $ctx->items[$r->order_item_id]->department_id === $filter['department_id'];
        })->pluck('id');

        return $ids->isEmpty() ? collect() : Result::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
    }

    private function failIfNothingDone(int $done, array $skipped, array $targets): void
    {
        if ($done === 0 && $skipped !== []) {
            $reason = $skipped[0]['reason'];
            $messages = [
                'forbidden' => 'You are not allowed to do this for these tests.', 'self_verification' => 'You entered these results; someone else must verify them.',
                'self_approval' => 'You entered these results; someone else must approve them.', 'critical_call_required' => 'A critical value needs a documented phone call before approval.',
                'not_verified' => 'These results must be verified before approval.', 'verification_not_required' => 'This department does not use a verification step.',
                'conflict_pending' => 'A typed value and an analyzer value differ: choose which one stands before verifying.',
            ];
            throw new LabRuleViolation($messages[$reason] ?? 'Nothing could be processed.', $reason, in_array($reason, ['forbidden', 'self_verification', 'self_approval'], true) ? 403 : 422, ['skipped' => $skipped]);
        }
    }

    private function lockOrder(Order $order): void
    {
        $o = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
        if ($o->status === 'cancelled') {
            throw new LabRuleViolation('This order was cancelled.', 'order_cancelled', 409);
        }
    }

    /** @param  list<string>  $itemIds */
    private function assertItemsEnterable(SheetContext $ctx, array $itemIds, User $by): void
    {
        $requireCollected = (bool) LabSettings::get('results.require_sample_collected', false);
        $samples = DB::table('sample_order_items as soi')->forCompany()->join('samples as s', 's.id', '=', 'soi.sample_id')->whereIn('soi.order_item_id', $itemIds)->get(['soi.order_item_id', 's.status'])->groupBy('order_item_id');

        foreach ($itemIds as $id) {
            $item = $ctx->items[$id] ?? throw new LabRuleViolation('That test is not on this order.', 'unknown_item', 422, ['order_item_id' => $id]);
            if ($item->kind !== 'lab') {
                throw new LabRuleViolation("{$item->name} is reported as a narrative report, not on the result sheet.", 'narrative_item', 422);
            }
            if (! $by->can($ctx->workflow[$item->department_id]['enter_permission'])) {
                throw new LabRuleViolation("You are not allowed to enter {$item->department} results.", 'forbidden', 403);
            }
            if ($requireCollected && $item->status === 'pending') {
                throw new LabRuleViolation("The sample for {$item->name} has not been collected yet.", 'sample_not_collected', 409);
            }
            $tubes = $samples[$id] ?? collect();
            if ($tubes->isNotEmpty() && $tubes->every(fn ($t) => $t->status === 'rejected')) {
                throw new LabRuleViolation("The sample for {$item->name} was rejected.", 'sample_rejected', 409);
            }
        }
    }

    private function enterableItemDepartment(Order $order, string $itemId, User $by): string
    {
        $ctx = $this->loader->load($order->id);
        $this->assertItemsEnterable($ctx, [$itemId], $by);

        return $ctx->items[$itemId]->department;
    }

    /** @param  list<string>  $itemIds @return array<string, string> order_item_id => sample id (only when the line has exactly one tube) */
    private function sampleByItem(array $itemIds): array
    {
        return DB::table('sample_order_items as soi')->forCompany()->join('samples as s', 's.id', '=', 'soi.sample_id')->whereIn('soi.order_item_id', $itemIds)->where('s.status', '<>', 'rejected')
            ->get(['soi.order_item_id', 'soi.sample_id'])->groupBy('order_item_id')->filter(fn ($g) => $g->count() === 1)->map(fn ($g) => $g->first()->sample_id)->all();
    }

    /** Line status follows its results: drafts = in progress, all entered = resulted, all verified = verified, all approved = approved. */
    public function refreshItems(array $itemIds): void
    {
        if ($itemIds === []) {
            return;
        }
        $rows = DB::table('results')->forCompany()->whereIn('order_item_id', $itemIds)->groupBy('order_item_id', 'status')->selectRaw('order_item_id, status, COUNT(*) AS n')->get()->groupBy('order_item_id');

        foreach ($itemIds as $id) {
            $set = ($rows[$id] ?? collect())->pluck('status')->all();
            if ($set === []) {
                continue;
            }
            $new = match (true) {
                array_diff($set, ['approved', 'amended']) === [] => 'approved',
                array_diff($set, ['verified', 'approved', 'amended']) === [] => 'verified',
                (bool) array_intersect($set, ['draft', 'pending']) => 'in_progress',
                default => 'resulted',
            };
            DB::table('order_items')->forCompany()->where('id', $id)->whereIn('status', ['pending', 'sample_collected', 'in_progress', 'resulted', 'verified', 'approved'])->update(['status' => $new, 'updated_at' => now()]);
        }
    }

    private function notifyReady(SheetContext $ctx, Order $order, array $itemIds, int $count, User $by): void
    {
        $needsVerify = collect($itemIds)->contains(fn ($i) => $ctx->workflow[$ctx->items[$i]->department_id]['requires_verification']);
        $notification = $needsVerify ? new ResultReadyToVerify($order->id, $order->order_no, $count) : new ResultReadyToApprove($order->id, $order->order_no, $count);
        $this->notifier->toPermission($needsVerify ? 'results.verify' : 'results.approve', $notification, $order->branch_id, [$by->getKey()]);
        $this->notifyProcessingBranches($order, $count, $needsVerify ? 'verify' : 'approve', $by);
    }

    /** Tubes processed at another branch: the people there who can act on the next step hear about it too (the order's own branch was told above). */
    private function notifyProcessingBranches(Order $order, int $count, string $stage, User $by): void
    {
        $branches = DB::table('sample_transfers as t')->forCompany()->join('samples as s', 's.id', '=', 't.sample_id')
            ->where('s.order_id', $order->id)->where('t.status', 'received')->where('t.to_branch_id', '<>', $order->branch_id)->distinct()->pluck('t.to_branch_id');
        foreach ($branches as $branchId) {
            $this->notifier->toPermission($stage === 'verify' ? 'results.verify' : 'results.approve', new ResultReadyAtProcessingBranch($order->id, $order->order_no, $count, $stage), $branchId, [$by->getKey()]);
        }
    }

    private function f(mixed $v): ?float
    {
        return $v === null ? null : (float) $v;
    }
}
