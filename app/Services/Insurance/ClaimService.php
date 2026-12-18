<?php

namespace App\Services\Insurance;

use App\Exceptions\LabRuleViolation;
use App\Models\Insurance\Claim;
use App\Models\User;
use App\Services\NumberSequenceService;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The claim state machine and everything that changes a claim. Every public method runs in ONE transaction on a row-locked claim, so two users can never
 * move the same claim at once, and every move writes a claim_events row (who, when, from -> to, reason code, note).
 *
 *   draft -> ready -> submitted -> acknowledged -> under_review -> approved | partially_approved | rejected -> paid | partially_paid -> closed
 *   rejected / partially_approved -> appealed | resubmitted -> (back into review) ; draft / ready -> cancelled ; an order cancelled after sending -> cancelled
 */
class ClaimService
{
    /** @var array<string, list<string>> */
    public const TRANSITIONS = [
        'draft' => ['ready', 'cancelled'],
        'ready' => ['draft', 'submitted', 'cancelled'],
        'submitted' => ['acknowledged', 'under_review', 'approved', 'partially_approved', 'rejected', 'cancelled'],
        'acknowledged' => ['under_review', 'approved', 'partially_approved', 'rejected', 'cancelled'],
        'under_review' => ['approved', 'partially_approved', 'rejected', 'cancelled'],
        'approved' => ['partially_paid', 'paid', 'cancelled'],
        'partially_approved' => ['partially_paid', 'paid', 'appealed', 'resubmitted', 'closed', 'cancelled'],
        'rejected' => ['appealed', 'resubmitted', 'closed', 'cancelled'],
        'appealed' => ['under_review', 'approved', 'partially_approved', 'rejected', 'cancelled'],
        'resubmitted' => ['acknowledged', 'under_review', 'approved', 'partially_approved', 'rejected', 'cancelled'],
        'partially_paid' => ['paid', 'closed', 'appealed', 'cancelled'],
        'paid' => ['closed', 'appealed'],
        'closed' => [],
        'cancelled' => [],
    ];

    /** Statuses in which the insurer's decision may be recorded. */
    public const DECIDABLE = ['submitted', 'acknowledged', 'under_review', 'appealed', 'resubmitted'];

    /** Statuses in which money may be applied to the claim (payment advice) or written off. */
    public const SETTLEABLE = ['submitted', 'acknowledged', 'under_review', 'approved', 'partially_approved', 'rejected', 'appealed', 'resubmitted', 'partially_paid', 'paid'];

    /** The claim is "live" at the insurer: it counts in the aging and the receivable. */
    public const OPEN = ['draft', 'ready', 'submitted', 'acknowledged', 'under_review', 'approved', 'partially_approved', 'rejected', 'appealed', 'resubmitted', 'partially_paid', 'paid'];

    public function __construct(private readonly NumberSequenceService $numbers, private readonly CurrentTenant $tenant, private readonly DuplicateGuard $duplicates) {}

    /**
     * The draft claim of a freshly billed order. Called by InsuranceOrderService inside the order transaction.
     *
     * @param  list<array{coverage_line_id: string, description: string, amount: int}>  $lines  covered lines with an insurer amount
     */
    public function createDraft(object $coverage, int $windowDays, array $lines, User $by, string $insurerId, string $patientId): ?Claim
    {
        $billed = array_sum(array_column($lines, 'amount'));
        if ($billed <= 0) {
            return null;
        }

        $claim = new Claim([
            'claim_no' => $this->numbers->next('claim', null, null, $coverage->company_id), 'order_coverage_id' => $coverage->id, 'invoice_id' => $coverage->invoice_id, 'insurer_id' => $insurerId,
            'patient_id' => $patientId, 'patient_coverage_id' => $coverage->patient_coverage_id, 'service_date' => $coverage->service_date, 'billed_amount' => Money::fmt($billed),
            'submit_by' => Carbon::parse($coverage->service_date)->addDays($windowDays)->toDateString(), 'created_by' => $by->getKey(),
        ]);
        $claim->branch_id = $coverage->branch_id;
        $claim->save();

        DB::table('claim_lines')->insert(array_map(fn ($l) => ['id' => Str::uuid7()->toString(), 'company_id' => $claim->company_id, 'claim_id' => $claim->id, 'order_coverage_line_id' => $l['coverage_line_id'],
            'description' => mb_substr($l['description'], 0, 255), 'billed_amount' => Money::fmt($l['amount'])], $lines));
        $this->event($claim, 'created', null, 'draft', $by, null, 'Created with the order');

        return $claim;
    }

    public function ready(string $claimId, User $by, ?string $lateReason = null, ?string $duplicateReason = null): Claim
    {
        return $this->locked($claimId, function (Claim $c) use ($by, $lateReason, $duplicateReason) {
            $this->assertMove($c, 'ready');

            $missing = DB::table('claim_lines as cl')->join('order_coverage_lines as ocl', fn ($j) => $j->on('ocl.id', '=', 'cl.order_coverage_line_id')->on('ocl.company_id', '=', 'cl.company_id'))
                ->where('cl.company_id', $c->company_id)->where('cl.claim_id', $c->id)->where('ocl.preauth_status', 'missing')->pluck('cl.description')->all();
            if ($missing !== []) {
                throw new LabRuleViolation('Pre-authorisation is required before this claim can be sent: '.implode(', ', $missing).'. Request it under Pre-authorisations, then attach it to this order.', 'preauth_required', 422, ['tests' => $missing]);
            }

            $today = $this->today($c->company_id);
            if ($today > $c->submit_by->toDateString()) {
                if ($lateReason === null || trim($lateReason) === '') {
                    throw new LabRuleViolation('The filing window for this claim closed on '.$c->submit_by->toDateString().'. Give the reason it is sent late (the insurer may still refuse it).', 'claim_window_expired', 422, ['submit_by' => $c->submit_by->toDateString()]);
                }
                $c->late_override_reason = mb_substr($lateReason, 0, 255);
            }

            $dupes = $this->duplicates->suspects($c);
            if ($dupes !== []) {
                if ($duplicateReason === null || trim($duplicateReason) === '') {
                    throw new LabRuleViolation('This looks like a duplicate of '.implode(', ', array_column($dupes, 'claim_no')).' (same member, same day, same test). Check it, or give the reason it is a separate claim.', 'duplicate_claim', 409, ['claims' => $dupes]);
                }
                $c->duplicate_override_reason = mb_substr($duplicateReason, 0, 255);
            }

            $c->forceFill(['ready_at' => now()]);

            return $this->move($c, 'ready', 'ready', $by, null, $c->late_override_reason ? 'Sent late: '.$c->late_override_reason : null);
        });
    }

    public function unready(string $claimId, User $by): Claim
    {
        return $this->locked($claimId, fn (Claim $c) => $this->move($c->forceFill(['ready_at' => null]), 'draft', 'returned_to_draft', $by));
    }

    /** The claim left the lab inside a submission to the insurer. */
    public function markSubmitted(string $claimId, User $by, string $submissionNo): Claim
    {
        return $this->locked($claimId, fn (Claim $c) => $this->move($c->forceFill(['submitted_at' => $c->submitted_at ?? now()]), 'submitted', 'submitted', $by, null, "Sent in submission {$submissionNo}"));
    }

    public function acknowledge(string $claimId, User $by, ?string $insurerRef = null): Claim
    {
        return $this->locked($claimId, function (Claim $c) use ($by, $insurerRef) {
            $insurerRef === null || $c->forceFill(['insurer_claim_ref' => mb_substr($insurerRef, 0, 80)]);

            return $this->move($c, 'acknowledged', 'acknowledged', $by, null, $insurerRef ? "Insurer reference {$insurerRef}" : null);
        });
    }

    public function review(string $claimId, User $by): Claim
    {
        return $this->locked($claimId, fn (Claim $c) => $this->move($c, 'under_review', 'under_review', $by));
    }

    /**
     * Record the insurer's decision.
     *
     * @param  array<string, array{approved_amount?: float|int|string, denial_reason_id?: ?string, note?: ?string}>  $lines  keyed by claim line id (partially_approved only)
     */
    public function adjudicate(string $claimId, string $decision, array $lines, ?string $denialReasonId, ?string $note, User $by): Claim
    {
        return $this->locked($claimId, function (Claim $c) use ($decision, $lines, $denialReasonId, $note, $by) {
            if (! in_array($c->status, self::DECIDABLE, true)) {
                throw new LabRuleViolation("A {$c->status} claim has no decision to record.", 'claim_state', 409, ['status' => $c->status]);
            }
            if (! in_array($decision, ['approved', 'partially_approved', 'rejected'], true)) {
                throw new LabRuleViolation('Unknown decision.', 'claim_decision', 422);
            }

            $rows = DB::table('claim_lines')->where('company_id', $c->company_id)->where('claim_id', $c->id)->orderBy('id')->lockForUpdate()->get();
            $approvedTotal = 0;
            $updates = [];

            foreach ($rows as $row) {
                $billed = Money::cents($row->billed_amount);
                $in = $lines[$row->id] ?? [];
                $approved = match ($decision) {
                    'approved' => $billed,
                    'rejected' => 0,
                    default => array_key_exists('approved_amount', $in) ? Money::cents($in['approved_amount']) : $billed,
                };
                if ($approved < 0 || $approved > $billed) {
                    throw new LabRuleViolation("The approved amount of {$row->description} must be between 0 and ".Money::fmt($billed).'.', 'claim_line_amount', 422, ['line' => $row->id]);
                }
                $reason = $in['denial_reason_id'] ?? ($approved < $billed ? $denialReasonId : null);
                if ($approved < $billed && $reason === null) {
                    throw new LabRuleViolation("Give a denial reason for {$row->description}.", 'denial_reason_required', 422, ['line' => $row->id]);
                }
                $reason === null || DB::table('denial_reasons')->where('company_id', $c->company_id)->where('id', $reason)->exists() || throw new LabRuleViolation('Unknown denial reason.', 'denial_reason', 422);
                $approvedTotal += $approved;
                $updates[$row->id] = ['approved_amount' => Money::fmt($approved), 'rejected_amount' => Money::fmt($billed - $approved), 'denial_reason_id' => $approved < $billed ? $reason : null, 'note' => $in['note'] ?? null];
            }

            $billedTotal = Money::cents($c->billed_amount);
            if ($decision === 'partially_approved' && ($approvedTotal === 0 || $approvedTotal >= $billedTotal)) {
                throw new LabRuleViolation('A partial approval must approve some of the claim but not all of it.', 'claim_decision', 422);
            }
            if ($approvedTotal < Money::cents($c->paid_amount)) {
                throw new LabRuleViolation('The insurer already paid more than this decision approves.', 'claim_decision', 422, ['paid' => $c->paid_amount]);
            }

            foreach ($updates as $id => $u) {
                DB::table('claim_lines')->forCompany()->where('id', $id)->update($u);
            }
            $c->forceFill(['approved_amount' => Money::fmt($approvedTotal), 'rejected_amount' => Money::fmt($billedTotal - $approvedTotal)]);

            return $this->move($c, $decision, 'decision', $by, $decision === 'approved' ? null : $denialReasonId, $note);
        });
    }

    /** The insurer paid before any decision was recorded: the payment is the decision (approved in full, less $shortfall cents it disallowed). */
    public function decideFromPayment(string $claimId, int $shortfall, ?string $denialReasonId, string $note, User $by): Claim
    {
        return $this->locked($claimId, function (Claim $c) use ($shortfall, $denialReasonId, $note, $by) {
            $billed = Money::cents($c->billed_amount);
            if ($shortfall < 0 || $shortfall >= $billed) {
                throw new LabRuleViolation('The shortfall must be less than the claim amount.', 'claim_decision', 422);
            }
            $rows = DB::table('claim_lines')->where('company_id', $c->company_id)->where('claim_id', $c->id)->orderBy('id')->get();
            $cuts = Money::allocate($shortfall, $rows->map(fn ($r) => Money::cents($r->billed_amount))->all());
            foreach ($rows as $i => $r) {
                DB::table('claim_lines')->forCompany()->where('id', $r->id)->update(['approved_amount' => Money::fmt(Money::cents($r->billed_amount) - $cuts[$i]), 'rejected_amount' => Money::fmt($cuts[$i]), 'denial_reason_id' => $cuts[$i] > 0 ? $denialReasonId : null]);
            }
            $c->forceFill(['approved_amount' => Money::fmt($billed - $shortfall), 'rejected_amount' => Money::fmt($shortfall)]);

            return $this->move($c, $shortfall > 0 ? 'partially_approved' : 'approved', 'decision', $by, $shortfall > 0 ? $denialReasonId : null, $note);
        });
    }

    /** Dispute a rejection or a short approval. A reason is required; the denial code it answers is optional but recommended. */
    public function appeal(string $claimId, string $reason, ?string $denialReasonId, User $by): Claim
    {
        return $this->locked($claimId, function (Claim $c) use ($reason, $denialReasonId, $by) {
            if (trim($reason) === '') {
                throw new LabRuleViolation('Say why the decision is wrong (it goes to the insurer).', 'appeal_reason', 422);
            }
            $c->forceFill(['appeal_count' => $c->appeal_count + 1]);

            return $this->move($c, 'appealed', 'appealed', $by, $denialReasonId, $reason);
        });
    }

    /** Send a corrected claim again (a missing document added, a wrong amount fixed). */
    public function resubmit(string $claimId, string $note, ?string $denialReasonId, User $by): Claim
    {
        return $this->locked($claimId, function (Claim $c) use ($note, $denialReasonId, $by) {
            if (trim($note) === '') {
                throw new LabRuleViolation('Say what was corrected.', 'resubmit_reason', 422);
            }

            return $this->move($c, 'resubmitted', 'resubmitted', $by, $denialReasonId, $note);
        });
    }

    public function close(string $claimId, User $by): Claim
    {
        return $this->locked($claimId, function (Claim $c) use ($by) {
            if (Money::cents($c->outstanding) !== 0) {
                throw new LabRuleViolation('The claim still has '.Money::fmt(Money::cents($c->outstanding)).' outstanding. Record the payment, or write it off, before closing.', 'claim_outstanding', 422, ['outstanding' => $c->outstanding]);
            }

            return $this->move($c->forceFill(['closed_at' => now()]), 'closed', 'closed', $by);
        });
    }

    /** Cancel a claim by hand (draft / ready only: a claim the insurer has seen is withdrawn by cancelling its order). */
    public function cancel(string $claimId, string $reason, User $by): Claim
    {
        return $this->locked($claimId, function (Claim $c) use ($reason, $by) {
            if (! in_array($c->status, ['draft', 'ready'], true)) {
                throw new LabRuleViolation('Only a claim that has not been sent can be cancelled here.', 'claim_state', 409, ['status' => $c->status]);
            }

            return $this->move($c->forceFill(['cancelled_at' => now()]), 'cancelled', 'cancelled', $by, null, $reason);
        });
    }

    /** The order was cancelled: its claim goes with it (even after it was sent, as long as no money moved). Called inside the order's transaction. */
    public function cancelForOrder(string $orderCoverageId, string $reason, User $by): void
    {
        $claim = Claim::query()->where('order_coverage_id', $orderCoverageId)->where('status', '<>', 'cancelled')->lockForUpdate()->first();
        if ($claim === null) {
            return;
        }
        if (Money::cents($claim->paid_amount) > 0 || Money::cents($claim->written_off_amount) > 0) {
            throw new LabRuleViolation("The insurer already paid {$claim->paid_amount} on claim {$claim->claim_no}. Reverse the payment advice first, then cancel the order.", 'claim_paid', 409, ['claim_no' => $claim->claim_no]);
        }
        $this->move($claim->forceFill(['cancelled_at' => now()]), 'cancelled', $claim->submitted_at ? 'order_cancelled' : 'cancelled', $by, null, 'Order cancelled: '.$reason, force: true);
    }

    /**
     * Re-add up payments and write-offs (the single source of truth) and bring the status in line. Call inside the transaction that changed them.
     */
    public function recalculate(string $claimId, ?User $by = null, ?string $event = null): Claim
    {
        $c = Claim::query()->whereKey($claimId)->lockForUpdate()->firstOrFail();
        $paid = Money::cents(DB::table('remittance_allocations as a')->join('insurer_remittances as r', fn ($j) => $j->on('r.id', '=', 'a.remittance_id')->on('r.company_id', '=', 'a.company_id'))
            ->where('a.company_id', $c->company_id)->where('a.claim_id', $c->id)->where('r.status', 'posted')->sum('a.amount'));
        $off = Money::cents(DB::table('claim_write_offs')->where('company_id', $c->company_id)->where('claim_id', $c->id)->sum('amount'));
        $billed = Money::cents($c->billed_amount);
        $approved = $c->approved_amount === null ? null : Money::cents($c->approved_amount);
        $c->forceFill(['paid_amount' => Money::fmt($paid), 'written_off_amount' => Money::fmt($off)]);
        $to = $c->status;

        if (in_array($c->status, ['submitted', 'acknowledged', 'under_review', 'approved', 'partially_approved', 'rejected', 'partially_paid', 'paid', 'closed'], true)) {
            $to = match (true) {
                $billed - $paid - $off === 0 && $off > 0 => 'closed',
                $paid > 0 && $approved !== null && $paid >= $approved => 'paid',
                $paid > 0 => 'partially_paid',
                $approved === null => $c->status === 'closed' ? 'submitted' : $c->status,
                $approved >= $billed => 'approved',
                $approved > 0 => 'partially_approved',
                default => 'rejected',
            };
        }
        $c->forceFill(['closed_at' => $to === 'closed' ? ($c->closed_at ?? now()) : null]);

        if ($to !== $c->status) {
            $from = $c->status;
            $c->forceFill(['status' => $to])->save();
            $this->event($c, $event ?? 'money_recalculated', $from, $to, $by, null, null);
        } else {
            $c->save();
        }

        return $c;
    }

    // ------------------------------------------------------------------ plumbing

    /** @return Claim the locked, up-to-date claim after $fn ran */
    private function locked(string $claimId, \Closure $fn): Claim
    {
        return DB::transaction(function () use ($claimId, $fn) {
            $claim = Claim::query()->whereKey($claimId)->lockForUpdate()->firstOrFail();

            return $fn($claim);
        });
    }

    private function assertMove(Claim $c, string $to): void
    {
        if (! in_array($to, self::TRANSITIONS[$c->status] ?? [], true)) {
            throw new LabRuleViolation("A claim that is {$c->status} cannot become {$to}.", 'claim_state', 409, ['status' => $c->status, 'to' => $to]);
        }
    }

    private function move(Claim $c, string $to, string $event, ?User $by, ?string $denialReasonId = null, ?string $note = null, bool $force = false): Claim
    {
        $force || $this->assertMove($c, $to);
        $from = $c->status;
        $c->forceFill(['status' => $to])->save();
        $this->event($c, $event, $from, $to, $by, $denialReasonId, $note);

        return $c;
    }

    public function event(Claim $c, string $event, ?string $from, string $to, ?User $by, ?string $denialReasonId = null, ?string $note = null): void
    {
        DB::table('claim_events')->insert([
            'id' => Str::uuid7()->toString(), 'company_id' => $c->company_id, 'claim_id' => $c->id, 'event' => $event, 'from_status' => $from, 'to_status' => $to, 'denial_reason_id' => $denialReasonId,
            'note' => $note === null ? null : mb_substr($note, 0, 500), 'actor_id' => ($by ?? $this->tenant->user())?->getKey() ?? $c->created_by, 'created_at' => now(),
        ]);
    }

    public function today(string $companyId): string
    {
        return Carbon::now((string) (DB::table('companies')->where('id', $companyId)->value('timezone') ?: config('app.timezone')))->toDateString();
    }
}
