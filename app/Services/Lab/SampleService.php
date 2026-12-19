<?php

namespace App\Services\Lab;

use App\Exceptions\LabRuleViolation;
use App\Models\Lab\RejectionReason;
use App\Models\Order\Sample;
use App\Models\Order\SampleTransfer;
use App\Models\Scopes\BranchScope;
use App\Models\Scopes\TransferScope;
use App\Models\User;
use App\Notifications\SampleRejected;
use App\Support\Lab\SampleNumbering;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Tubes: one sample per (sample type, container) of an order, barcode per tube, collect -> receive / reject (with reason, optional re-collect). */
class SampleService
{
    public function __construct(private SampleNumberer $numbers, private OrderStatusSync $status, private LabNotifier $notifier, private LabAudit $audit) {}

    /**
     * Group the order's test lines by sample type + container and create one sample (with barcode) per group.
     * Tests without a sample type (imaging / narrative) need no tube.
     *
     * @param  Collection<int, object{order_item_id: string, test: object}>  $lines
     * @return Collection<int, Sample>
     */
    public function createForLines(string $orderId, string $branchId, Collection $lines, ?User $collectedBy = null): Collection
    {
        $samples = collect();
        // when staff type every barcode, a tube cannot be "collected" before it has one: it waits (with a placeholder) for the collection desk
        $collectedBy = $this->numbers->mode((string) app(CurrentTenant::class)->companyId(), $branchId) === 'manual' ? null : $collectedBy;

        $groups = $lines->filter(fn ($l) => $l->test->sample_type_id !== null)->groupBy(fn ($l) => $l->test->sample_type_id.'|'.($l->test->container_id ?? ''));
        foreach ($groups as $group) {
            $first = $group->first()->test;
            $sample = Sample::create([
                'order_id' => $orderId, 'branch_id' => $branchId, 'sample_type_id' => $first->sample_type_id, 'container_id' => $first->container_id,
                'barcode' => $this->newBarcode($branchId, $first->sample_type_id),
            ])->refresh();
            DB::table('sample_order_items')->insert($group->map(fn ($l) => [
                'id' => Str::uuid7()->toString(), 'company_id' => $sample->company_id, 'sample_id' => $sample->id, 'order_item_id' => $l->order_item_id,
            ])->all());

            if ($collectedBy !== null) {
                $sample->markCollected($collectedBy);
            }
            $samples->push($sample);
        }

        return $samples;
    }

    /** Whether the lab numbers tubes itself (auto), only by scan (manual) or both; also tells the order screen not to collect in one step when staff must scan. */
    public function numberingMode(?string $branchId): string
    {
        return $this->numbers->mode((string) app(CurrentTenant::class)->companyId(), $branchId);
    }

    private function newBarcode(string $branchId, ?string $sampleTypeId): string
    {
        $mode = $this->numberingMode($branchId);

        return $mode === 'manual' ? SampleNumbering::placeholder() : $this->numbers->generate($branchId, $sampleTypeId);
    }

    /** @param  string|null  $barcode  a scanned or typed tube barcode (modes manual / auto_or_scan); required in manual mode while the tube still has no number */
    public function collect(Sample $sample, User $by, ?string $barcode = null): Sample
    {
        return DB::transaction(function () use ($sample, $by, $barcode) {
            $sample = $this->lock($sample);
            $this->assertHandledHere($sample);
            $this->assignAtCollection($sample, $barcode, $by);
            $this->guarded(fn () => $sample->markCollected($by));
            $this->moveItems($sample->id, 'pending', 'sample_collected');

            return $sample;
        });
    }

    private function assignAtCollection(Sample $sample, ?string $barcode, User $by): void
    {
        $mode = $this->numbering($sample);
        $barcode = $barcode === null ? null : trim($barcode);

        if ($barcode === null || $barcode === '') {
            if ($mode === 'manual' && SampleNumbering::isPlaceholder($sample->barcode)) {
                throw new LabRuleViolation('Scan or type the tube barcode before collecting.', 'barcode_required', 422);
            }

            return;
        }

        if ($mode === 'auto') {
            throw new LabRuleViolation('This lab numbers tubes automatically (Settings > Sample numbering); a scanned barcode is not accepted.', 'barcode_not_allowed', 422);
        }

        $this->setBarcode($sample, $this->numbers->acceptManual((string) $sample->company_id, $barcode, $sample->id), $by, 'collection');
    }

    private function numbering(Sample $sample): string
    {
        return $this->numbers->mode((string) $sample->company_id, (string) $sample->branch_id);
    }

    /** Change the number of an existing tube (needs samples.edit_barcode at the controller): validated, audited; the caller reprints the label. */
    public function changeBarcode(Sample $sample, string $barcode, User $by): Sample
    {
        return DB::transaction(function () use ($sample, $barcode, $by) {
            $sample = $this->lock($sample);
            $this->assertHandledHere($sample);

            if (in_array($sample->status, ['rejected', 'disposed'], true)) {
                throw new LabRuleViolation('The number of a rejected tube cannot be changed.', 'sample_state', 409);
            }

            $this->setBarcode($sample, $this->numbers->acceptManual((string) $sample->company_id, $barcode, $sample->id), $by, 'edit');

            return $sample;
        });
    }

    private function setBarcode(Sample $sample, string $code, User $by, string $via): void
    {
        $old = (string) $sample->barcode;

        if ($old === $code) {
            return;
        }

        try {
            DB::transaction(fn () => $sample->forceFill(['barcode' => $code])->save()); // savepoint: a unique-index race must not poison the outer transaction
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') {
                throw new LabRuleViolation("The tube barcode {$code} is already in use.", 'barcode_duplicate', 422, ['barcode' => $code]);
            }

            throw $e;
        }

        $this->audit->custom((string) $sample->company_id, (string) $sample->branch_id, 'sample_barcode_changed', $sample->getMorphClass(), (string) $sample->id, ['barcode' => $old], ['barcode' => $code, 'via' => $via, 'by' => $by->getKey()]);
    }

    /** @param  bool  $viaTransfer  true only from SampleTransferService: the receiving branch's scan of a tube that was sent to it */
    public function receive(Sample $sample, User $by, bool $viaTransfer = false): Sample
    {
        return DB::transaction(function () use ($sample, $by, $viaTransfer) {
            $sample = $this->lock($sample, $viaTransfer);
            $viaTransfer || $this->assertHandledHere($sample);
            $this->guarded(fn () => $sample->markReceived($by));
            $this->moveItems($sample->id, 'sample_collected', 'in_progress');

            return $sample;
        });
    }

    /** Reject a tube. With a re-collection reason a fresh pending tube (new barcode) replaces it and the lines go back to `pending`. */
    public function reject(Sample $sample, RejectionReason $reason, ?string $note, User $by): array
    {
        return DB::transaction(function () use ($sample, $reason, $note, $by) {
            $sample = $this->lock($sample);
            $this->assertHandledHere($sample);
            $this->guarded(fn () => $sample->reject($reason, $note));

            $itemIds = DB::table('sample_order_items')->where('sample_id', $sample->id)->pluck('order_item_id');
            $replacement = null;

            if ($reason->requires_recollection) {
                $replacement = Sample::create([
                    'order_id' => $sample->order_id, 'branch_id' => $sample->branch_id, 'sample_type_id' => $sample->sample_type_id, 'container_id' => $sample->container_id,
                    'barcode' => $this->newBarcode($sample->branch_id, $sample->sample_type_id),
                ])->refresh();
                DB::table('sample_order_items')->insert($itemIds->map(fn ($id) => [
                    'id' => Str::uuid7()->toString(), 'company_id' => $sample->company_id, 'sample_id' => $replacement->id, 'order_item_id' => $id,
                ])->all());
                DB::table('order_items')->forCompany()->whereIn('id', $itemIds)->whereIn('status', ['sample_collected', 'in_progress'])->update(['status' => 'pending', 'updated_at' => now()]);
            }

            $this->status->refresh($sample->order_id);
            $orderNo = (string) DB::table('orders')->forCompany()->where('id', $sample->order_id)->value('order_no');
            $this->notifier->toPermission('samples.collect', new SampleRejected($sample->id, $sample->order_id, $sample->barcode, $reason->name), $sample->branch_id, [$by->getKey()]);

            return ['sample' => $sample->refresh(), 'replacement' => $replacement, 'order_no' => $orderNo];
        });
    }

    /**
     * A tube on a transfer is handled through Samples > Transfers only (send, receive, reject = return to sender), and only its own branch
     * may collect or reject it; otherwise a branch could receive or discard a tube that is in somebody else's hands.
     */
    private function assertHandledHere(Sample $sample): void
    {
        $branch = app(CurrentTenant::class)->branchId();

        if ($branch !== null && (string) $sample->branch_id !== $branch) {
            throw new LabRuleViolation('This tube belongs to another branch.', 'sample_other_branch', 409);
        }

        if (SampleTransfer::query()->withoutGlobalScopes([TransferScope::class])->where('sample_id', $sample->id)->whereIn('status', SampleTransfer::LIVE)->exists()) {
            throw new LabRuleViolation('This tube is on a branch transfer: use Samples > Transfers.', 'sample_in_transfer', 409);
        }
    }

    private function lock(Sample $sample, bool $anyBranch = false): Sample
    {
        return Sample::query()->when($anyBranch, fn ($q) => $q->withoutGlobalScope(BranchScope::class))->whereKey($sample->getKey())->lockForUpdate()->firstOrFail();
    }

    private function moveItems(string $sampleId, string $from, string $to): void
    {
        $itemIds = DB::table('sample_order_items')->forCompany()->where('sample_id', $sampleId)->pluck('order_item_id');
        $orderId = DB::table('samples')->forCompany()->where('id', $sampleId)->value('order_id');

        // a line with several tubes only moves when every tube has been collected/received
        $blocking = DB::table('sample_order_items as soi')->forCompany()->join('samples as s', 's.id', '=', 'soi.sample_id')->whereIn('soi.order_item_id', $itemIds)
            ->where('s.id', '<>', $sampleId)->whereIn('s.status', $to === 'in_progress' ? ['pending', 'collected'] : ['pending'])->pluck('soi.order_item_id');

        DB::table('order_items')->forCompany()->whereIn('id', $itemIds->diff($blocking))->where('status', $from)->update(['status' => $to, 'updated_at' => now()]);
        $this->status->refresh($orderId);
    }

    private function guarded(callable $fn): void
    {
        try {
            $fn();
        } catch (InvalidArgumentException $e) {
            throw new LabRuleViolation($e->getMessage(), 'sample_state', 409);
        }
    }
}
