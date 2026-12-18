<?php

namespace App\Services\Lab;

use App\Exceptions\LabRuleViolation;
use App\Models\Branch;
use App\Models\Order\Sample;
use App\Models\Order\SampleTransfer;
use App\Models\Scopes\BranchScope;
use App\Models\Scopes\TransferScope;
use App\Models\User;
use App\Notifications\SampleTransferRefused;
use App\Notifications\SampleTransferSent;
use App\Services\NumberSequenceService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Branch-to-branch referral of tubes inside ONE company: requested -> in_transit -> received | rejected | cancelled.
 * The tube keeps its branch, order, invoice and barcode; only this table records where it is. Every step runs in one transaction with the
 * transfer row locked (a double receive loses the race and gets `already_received`), writes audit_logs and never crosses a company
 * (composite FKs in the database, company scope in the models).
 */
class SampleTransferService
{
    public function __construct(private SampleService $samples, private NumberSequenceService $numbers, private LabAudit $audit, private CurrentTenant $tenant, private LabNotifier $notifier) {}

    /**
     * Put tubes on a manifest to another branch. All or nothing: one bad tube refuses the whole manifest (422 with the list).
     *
     * @param  list<string>  $barcodes
     * @param  array{reason?: ?string, courier?: ?string, temperature_note?: ?string}  $meta
     * @return array{manifest_no: string, transfers: Collection<int, SampleTransfer>}
     */
    public function create(User $by, array $barcodes, string $toBranchId, array $meta, bool $sendNow): array
    {
        $barcodes = array_values(array_unique($barcodes));
        $to = $this->activeBranch($toBranchId);

        return DB::transaction(function () use ($by, $barcodes, $to, $meta, $sendNow) {
            $found = Sample::query()->whereIn('barcode', $barcodes)->lockForUpdate()->get()->keyBy('barcode');
            $accessible = $this->tenant->accessibleBranchIds($by);
            $current = $this->tenant->branchId();
            $live = SampleTransfer::query()->withoutGlobalScopes([TransferScope::class])->whereIn('sample_id', $found->pluck('id'))->whereIn('status', SampleTransfer::LIVE)->pluck('sample_id')->all();

            $failed = [];
            foreach ($barcodes as $code) {
                $s = $found[$code] ?? null;
                $reason = match (true) {
                    $s === null => 'not_found',
                    ! in_array((string) $s->branch_id, $accessible, true) || ($current !== null && (string) $s->branch_id !== $current) => 'not_your_branch',
                    (string) $s->branch_id === $to->id => 'same_branch',
                    in_array($s->id, $live, true) => 'already_in_transfer',
                    $s->status !== 'collected' => 'not_collected',
                    default => null,
                };
                if ($reason !== null) {
                    $failed[] = ['barcode' => $code, 'reason' => $reason];
                }
            }

            if ($failed !== []) {
                throw new LabRuleViolation('Some tubes cannot be sent: '.collect($failed)->map(fn ($f) => "{$f['barcode']} ({$f['reason']})")->implode(', '), 'transfer_invalid', 422, ['failed' => $failed]);
            }

            $fromIds = $found->pluck('branch_id')->unique();
            if ($fromIds->count() !== 1) {
                throw new LabRuleViolation('One manifest carries tubes of one sending branch only: switch branch or send them separately.', 'mixed_branches', 422);
            }

            $from = (string) $fromIds->first();
            $manifest = $this->numbers->next('sample_transfer', $from);
            $transfers = collect();

            foreach ($barcodes as $code) {
                $t = new SampleTransfer;
                $t->forceFill([
                    'sample_id' => $found[$code]->id, 'from_branch_id' => $from, 'to_branch_id' => $to->id, 'manifest_no' => $manifest,
                    'status' => $sendNow ? 'in_transit' : 'requested', 'reason' => $this->clean($meta['reason'] ?? null), 'courier' => $this->clean($meta['courier'] ?? null),
                    'temperature_note' => $this->clean($meta['temperature_note'] ?? null), 'requested_by' => $by->getKey(), 'requested_at' => now(),
                    'dispatched_by' => $sendNow ? $by->getKey() : null, 'dispatched_at' => $sendNow ? now() : null,
                ])->save();
                $transfers->push($t);
                $this->sampleAudit($found[$code], $sendNow ? 'sample_transfer_dispatched' : 'sample_transfer_requested', $t, ['manifest_no' => $manifest]);
            }

            if ($sendNow) {
                $this->notifyBranch($transfers, 'samples.receive_transfer', 'to_branch_id', fn (string $branchName, int $n) => new SampleTransferSent($manifest, $n, $branchName), 'from_branch_id', $by);
            }

            return ['manifest_no' => $manifest, 'transfers' => $transfers];
        });
    }

    /** Hand a prepared manifest to the courier: every `requested` tube of it becomes `in_transit`. */
    public function dispatch(User $by, string $manifestNo, array $meta = []): Collection
    {
        return DB::transaction(function () use ($by, $manifestNo, $meta) {
            $rows = $this->lockManifest($manifestNo);
            $this->assertSender($by, $rows);
            $open = $rows->where('status', 'requested');

            if ($open->isEmpty()) {
                throw new LabRuleViolation('Nothing on this manifest is waiting to be sent.', 'transfer_state', 409);
            }

            foreach ($open as $t) {
                $t->forceFill(array_filter(['status' => 'in_transit', 'dispatched_by' => $by->getKey(), 'dispatched_at' => now(), 'courier' => $this->clean($meta['courier'] ?? null), 'temperature_note' => $this->clean($meta['temperature_note'] ?? null)], fn ($v) => $v !== null))->save();
                $this->sampleAudit(null, 'sample_transfer_dispatched', $t, ['manifest_no' => $manifestNo]);
            }

            $this->notifyBranch($open, 'samples.receive_transfer', 'to_branch_id', fn (string $branchName, int $n) => new SampleTransferSent($manifestNo, $n, $branchName), 'from_branch_id', $by);

            return $open->values();
        });
    }

    /** The sender takes a tube back before it is received. */
    public function cancel(User $by, string $transferId): SampleTransfer
    {
        return DB::transaction(function () use ($by, $transferId) {
            $t = SampleTransfer::query()->whereKey($transferId)->lockForUpdate()->firstOrFail();
            $this->assertSender($by, collect([$t]));

            if (! in_array($t->status, ['requested', 'in_transit'], true)) {
                throw new LabRuleViolation("A transfer that is {$t->status} cannot be cancelled.", 'transfer_state', 409);
            }

            $t->forceFill(['status' => 'cancelled', 'cancelled_by' => $by->getKey(), 'cancelled_at' => now()])->save();
            $this->sampleAudit(null, 'sample_transfer_cancelled', $t, ['manifest_no' => $t->manifest_no]);

            return $t;
        });
    }

    /** Cancel every tube of a manifest that is still `requested` or `in_transit`. */
    public function cancelManifest(User $by, string $manifestNo): Collection
    {
        return DB::transaction(function () use ($by, $manifestNo) {
            $rows = $this->lockManifest($manifestNo);
            $this->assertSender($by, $rows);
            $open = $rows->whereIn('status', ['requested', 'in_transit']);

            if ($open->isEmpty()) {
                throw new LabRuleViolation('Nothing on this manifest can be cancelled any more.', 'transfer_state', 409);
            }

            foreach ($open as $t) {
                $t->forceFill(['status' => 'cancelled', 'cancelled_by' => $by->getKey(), 'cancelled_at' => now()])->save();
                $this->sampleAudit(null, 'sample_transfer_cancelled', $t, ['manifest_no' => $manifestNo]);
            }

            return $open->values();
        });
    }

    /**
     * Receive scanned tubes at the destination. Each tube is its own transaction: one bad scan never stops the rest.
     *
     * @param  list<string>  $barcodes
     * @return array{received: list<string>, failed: list<array{barcode: string, reason: string}>}
     */
    public function receive(User $by, array $barcodes, ?string $conditionNote = null): array
    {
        $ok = [];
        $failed = [];

        foreach (array_values(array_unique($barcodes)) as $code) {
            try {
                DB::transaction(fn () => $this->receiveOne($by, $code, $this->clean($conditionNote)));
                $ok[] = $code;
            } catch (LabRuleViolation $e) {
                $failed[] = ['barcode' => $code, 'reason' => $e->reason];
            }
        }

        return ['received' => $ok, 'failed' => $failed];
    }

    private function receiveOne(User $by, string $barcode, ?string $note): void
    {
        $t = $this->lockByBarcode($barcode);
        $this->assertReceiver($by, $t);

        if ($t->status !== 'in_transit') {
            throw new LabRuleViolation('This tube is not on its way here.', match ($t->status) {
                'received' => 'already_received', 'requested' => 'not_dispatched', default => 'not_in_transit',
            }, 409);
        }

        $sample = Sample::query()->withoutGlobalScope(BranchScope::class)->findOrFail($t->sample_id);
        $t->forceFill(['status' => 'received', 'received_by' => $by->getKey(), 'received_at' => now(), 'condition_note' => $note])->save();
        $this->samples->receive($sample, $by, viaTransfer: true);
        $this->sampleAudit(null, 'sample_transfer_received', $t, ['manifest_no' => $t->manifest_no, 'condition_note' => $note], $t->to_branch_id);
    }

    /** The destination refuses a tube (leaked, wrong tube, too warm ...): it stays with the sender, who is told, and can send it again. */
    public function reject(User $by, string $transferId, string $note): SampleTransfer
    {
        return DB::transaction(function () use ($by, $transferId, $note) {
            $t = SampleTransfer::query()->whereKey($transferId)->lockForUpdate()->firstOrFail();
            $this->assertReceiver($by, $t);

            if ($t->status !== 'in_transit') {
                throw new LabRuleViolation("A transfer that is {$t->status} cannot be rejected.", 'transfer_state', 409);
            }

            $t->forceFill(['status' => 'rejected', 'rejected_by' => $by->getKey(), 'rejected_at' => now(), 'rejection_note' => $this->clean($note) ?? 'rejected'])->save();
            $this->sampleAudit(null, 'sample_transfer_rejected', $t, ['manifest_no' => $t->manifest_no, 'note' => $t->rejection_note], $t->to_branch_id);

            $this->notifyBranch(collect([$t]), 'samples.transfer', 'from_branch_id', fn (string $branchName, int $n) => new SampleTransferRefused((string) $t->manifest_no, $n, $branchName), 'to_branch_id', $by);

            return $t;
        });
    }

    // ------------------------------------------------------------------ helpers

    /** Tell the holders of $permission at the $target branch; the label names the other branch. Never lets a notification problem fail the transfer step. */
    private function notifyBranch(Collection $rows, string $permission, string $target, \Closure $make, string $other, User $by): void
    {
        try {
            $first = $rows->first();
            $name = (string) DB::table('branches')->forCompany()->where('id', $first->{$other})->value('name');
            $this->notifier->toPermission($permission, $make($name, $rows->count()), $first->{$target}, [$by->getKey()]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function activeBranch(string $id): Branch
    {
        $branch = Branch::query()->whereKey($id)->first();

        if ($branch === null) {
            throw new LabRuleViolation('Unknown destination branch.', 'branch_unknown', 422);
        }

        if (! $branch->is_active) {
            throw new LabRuleViolation('That branch is closed and cannot receive samples.', 'branch_closed', 422);
        }

        return $branch;
    }

    /** @return Collection<int, SampleTransfer> */
    private function lockManifest(string $manifestNo): Collection
    {
        $rows = SampleTransfer::query()->where('manifest_no', $manifestNo)->orderBy('id')->lockForUpdate()->get();

        return $rows->isEmpty() ? throw new LabRuleViolation('Manifest not found.', 'not_found', 404) : $rows;
    }

    private function lockByBarcode(string $barcode): SampleTransfer
    {
        $id = DB::table('sample_transfers as st')->join('samples as s', fn ($j) => $j->on('s.id', '=', 'st.sample_id')->on('s.company_id', '=', 'st.company_id'))
            ->where('st.company_id', $this->tenant->companyId())->where('s.barcode', $barcode)->whereIn('st.status', SampleTransfer::LIVE)
            ->orderByDesc('st.created_at')->value('st.id');

        $t = $id === null ? null : SampleTransfer::query()->whereKey($id)->lockForUpdate()->first();

        return $t ?? throw new LabRuleViolation('No transfer for this tube.', 'not_found', 404);
    }

    /** @param  Collection<int, SampleTransfer>  $rows */
    private function assertSender(User $by, Collection $rows): void
    {
        $from = (string) $rows->first()->from_branch_id;
        $current = $this->tenant->branchId();

        if (! in_array($from, $this->tenant->accessibleBranchIds($by), true) || ($current !== null && $current !== $from)) {
            throw new LabRuleViolation('Only the sending branch can do this.', 'wrong_branch', 403);
        }
    }

    private function assertReceiver(User $by, SampleTransfer $t): void
    {
        $to = (string) $t->to_branch_id;
        $current = $this->tenant->branchId();

        // accessibleBranchIds() lists active branches only, so a closed destination can never receive
        if (! in_array($to, $this->tenant->accessibleBranchIds($by), true)) {
            throw new LabRuleViolation('This tube is not addressed to a branch you can use.', 'wrong_branch', 403);
        }

        if ($current !== null && $current !== $to) {
            throw new LabRuleViolation('This tube is addressed to another branch: switch branch first.', 'wrong_branch', 403);
        }

        if (! (bool) DB::table('branches')->where('company_id', $t->company_id)->where('id', $to)->value('is_active')) {
            throw new LabRuleViolation('That branch is closed and cannot receive samples.', 'branch_closed', 409);
        }
    }

    private function sampleAudit(?Sample $sample, string $action, SampleTransfer $t, array $extra, ?string $branchId = null): void
    {
        $id = $sample?->id ?? $t->sample_id;
        $this->audit->custom((string) $t->company_id, $branchId ?? (string) $t->from_branch_id, $action, 'sample', (string) $id, null,
            ['transfer_id' => $t->id, 'from_branch_id' => $t->from_branch_id, 'to_branch_id' => $t->to_branch_id] + $extra);
    }

    private function clean(?string $v): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : mb_substr($v, 0, 255);
    }
}
