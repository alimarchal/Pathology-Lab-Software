<?php

namespace App\Services\Lab;

use App\Exceptions\LabRuleViolation;
use App\Models\Billing\ApprovalRequest;
use App\Models\Billing\Invoice;
use App\Models\Billing\Payment;
use App\Models\Billing\Waiver;
use App\Models\User;
use App\Notifications\ApprovalDecided;
use App\Notifications\ApprovalRequested;
use App\Services\Accounting\LedgerChainService;
use App\Support\Lab\Money;
use Illuminate\Support\Facades\DB;

/**
 * Maker-checker for money decisions. The maker files a request (discount above their limit, waiver, refund); a different user
 * holding the approving permission decides. Approval performs the action with the maker as creator and the checker as approver.
 */
class ApprovalRequestService
{
    public const PERMISSION = ['discount' => 'discounts.approve', 'waiver' => 'waivers.approve', 'refund' => 'payments.refund'];

    public const MAKER_PERMISSION = ['discount' => 'discounts.apply', 'waiver' => 'waivers.request', 'refund' => 'payments.create'];

    public function __construct(private InvoiceService $invoices, private PaymentService $payments, private LabNotifier $notifier, private DiscountPlanner $discounts) {}

    /** @param  array<string, mixed>  $payload  discount: mode,value | waiver: category,amount | refund: amount,method */
    public function open(string $kind, array $payload, string $reason, string $subjectId, User $by): ApprovalRequest
    {
        if (! $by->can(self::MAKER_PERMISSION[$kind])) {
            throw new LabRuleViolation('You are not allowed to ask for this.', 'forbidden', 403);
        }

        return DB::transaction(function () use ($kind, $payload, $reason, $subjectId, $by) {
            $subjectType = $kind === 'refund' ? 'payment' : 'invoice';
            $subject = $kind === 'refund' ? Payment::query()->findOrFail($subjectId) : Invoice::query()->findOrFail($subjectId);

            if ($kind === 'refund') {
                $this->assertRefundable($subject, Money::cents($payload['amount'] ?? 0));
            } else {
                $this->assertDiscountable($subject, $kind, $payload);
            }

            $request = ApprovalRequest::create([
                'branch_id' => $subject->branch_id, 'kind' => $kind, 'subject_type' => $subjectType, 'subject_id' => $subject->id,
                'payload' => $payload, 'reason' => $reason, 'requested_by' => $by->getKey(),
            ]);

            $this->notifier->toPermission(self::PERMISSION[$kind], new ApprovalRequested($request->id, $kind, (string) ($payload['amount'] ?? $payload['value'] ?? '')), $subject->branch_id, [$by->getKey()]);

            return $request->refresh();
        });
    }

    public function approve(ApprovalRequest $request, User $approver, ?string $note = null): ApprovalRequest
    {
        return DB::transaction(function () use ($request, $approver, $note) {
            app(LedgerChainService::class)->queue();
            $request = $this->pending($request);
            if ($request->requested_by === $approver->getKey()) {
                throw new LabRuleViolation('You cannot approve your own request.', 'self_approval', 403);
            }
            if (! $approver->can(self::PERMISSION[$request->kind])) {
                throw new LabRuleViolation('You are not allowed to approve this.', 'forbidden', 403);
            }

            $maker = User::query()->findOrFail($request->requested_by);
            $resultId = match ($request->kind) {
                'discount' => $this->runDiscount($request, $maker, $approver),
                'waiver' => $this->runWaiver($request, $maker, $approver),
                'refund' => $this->runRefund($request, $maker, $approver),
            };

            if ($request->kind !== 'refund') {   // nothing left to pay: reports held for the balance go out
                $this->payments->releaseHeldReports(Invoice::query()->findOrFail($request->subject_id));
            }

            $request->forceFill(['status' => 'approved', 'decided_by' => $approver->getKey(), 'decided_at' => now(), 'decision_note' => $note, 'result_id' => $resultId])->save();
            $this->notifier->toUsers([$maker], new ApprovalDecided($request->id, $request->kind, 'approved'));

            return $request->refresh();
        });
    }

    public function reject(ApprovalRequest $request, User $approver, ?string $note = null): ApprovalRequest
    {
        return DB::transaction(function () use ($request, $approver, $note) {
            $request = $this->pending($request);
            if ($request->requested_by === $approver->getKey()) {
                throw new LabRuleViolation('You cannot decide your own request.', 'self_approval', 403);
            }
            if (! $approver->can(self::PERMISSION[$request->kind])) {
                throw new LabRuleViolation('You are not allowed to decide this.', 'forbidden', 403);
            }

            $request->forceFill(['status' => 'rejected', 'decided_by' => $approver->getKey(), 'decided_at' => now(), 'decision_note' => $note])->save();
            $this->notifier->toUsers([User::query()->findOrFail($request->requested_by)], new ApprovalDecided($request->id, $request->kind, 'rejected'));

            return $request->refresh();
        });
    }

    public function cancel(ApprovalRequest $request, User $by): ApprovalRequest
    {
        return DB::transaction(function () use ($request, $by) {
            $request = $this->pending($request);
            if ($request->requested_by !== $by->getKey()) {
                throw new LabRuleViolation('Only the person who asked can withdraw a request.', 'forbidden', 403);
            }
            $request->forceFill(['status' => 'cancelled', 'decided_at' => now()])->save();

            return $request->refresh();
        });
    }

    /**
     * Discount on an invoice that already exists: given at once within the person's limit, otherwise filed for approval.
     *
     * @param  array{mode: string, value: mixed, reason?: ?string, type?: ?string}  $discount
     * @return array{applied: bool, approval: ?ApprovalRequest}
     */
    public function discountInvoice(Invoice $invoice, array $discount, User $by): array
    {
        return DB::transaction(function () use ($invoice, $discount, $by) {
            app(LedgerChainService::class)->queue();
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if (Money::cents($invoice->insurer_share) > 0) {
                throw new LabRuleViolation('Discounts and coupons cannot be combined with insurance; the contract price is the price.', 'insurance_discount', 422);
            }
            if (! in_array($invoice->status, ['issued', 'partially_paid', 'paid'], true)) {
                throw new LabRuleViolation("A {$invoice->status} invoice cannot be discounted.", 'invoice_not_open');
            }

            $given = Money::cents(DB::table('discounts')->forCompany()->where('invoice_id', $invoice->id)->where('source', 'manual')->sum('amount'));
            $plan = $this->discounts->plan($discount, $this->discountBase($invoice), $by, $given);
            if ($plan['apply']) {
                $this->invoices->applyDiscount($invoice, $plan['amount_cents'], $plan['mode'], $plan['value'], $plan['reason'], $by, $by, $plan['type']);
                $this->payments->releaseHeldReports($invoice->refresh());

                return ['applied' => true, 'approval' => null];
            }

            return ['applied' => false, 'approval' => $this->open('discount', ['mode' => $plan['mode'], 'value' => $plan['value']] + $plan['type'], $plan['reason'], $invoice->id, $by)];
        });
    }

    /**
     * A user holding waivers.approve waives an amount in one step. Only category `owner` may be self-approved (DB rule); everything
     * else must come through a request. Also used by the approval path.
     */
    public function waiveDirect(Invoice $invoice, string $category, int $amountCents, string $reason, User $by): Waiver
    {
        if ($category !== 'owner') {
            throw new LabRuleViolation('Only an owner waiver can be approved by the person who requests it; file a request instead.', 'self_approval', 403);
        }
        if (! $by->can('waivers.approve')) {
            throw new LabRuleViolation('You are not allowed to approve waivers.', 'forbidden', 403);
        }

        return DB::transaction(function () use ($invoice, $category, $amountCents, $reason, $by) {
            app(LedgerChainService::class)->queue();

            return $this->createWaiver($invoice, $category, $amountCents, $reason, $by, $by);
        });
    }

    private function runDiscount(ApprovalRequest $r, User $maker, User $approver): string
    {
        $invoice = Invoice::query()->findOrFail($r->subject_id);
        $p = $r->payload;
        $base = $this->discountBase($invoice);
        $amount = $p['mode'] === 'percent' ? (int) round($base * (float) $p['value'] / 100) : Money::cents($p['value']);

        return $this->invoices->applyDiscount($invoice, $amount, $p['mode'], (float) $p['value'], $r->reason, $maker, $approver, array_intersect_key($p, ['type_key' => 1, 'type_name' => 1]))->id;
    }

    private function runWaiver(ApprovalRequest $r, User $maker, User $approver): string
    {
        $invoice = Invoice::query()->findOrFail($r->subject_id);

        return $this->createWaiver($invoice, $r->payload['category'], Money::cents($r->payload['amount']), $r->reason, $maker, $approver)->id;
    }

    private function createWaiver(Invoice $invoice, string $category, int $amountCents, string $reason, User $maker, User $approver): Waiver
    {
        $waiver = Waiver::create([
            'branch_id' => $invoice->branch_id, 'invoice_id' => $invoice->id, 'category' => $category, 'amount' => Money::fmt($amountCents), 'reason' => $reason,
            'requested_by' => $maker->getKey(), 'approved_by' => $approver->getKey(), 'approved_at' => now(),
        ]);
        $this->invoices->applyDiscount($invoice, $amountCents, 'amount', $amountCents / 100, 'Waiver: '.$reason, $maker, $approver, ['source' => 'waiver', 'waiver_id' => $waiver->id]);

        return $waiver;
    }

    private function runRefund(ApprovalRequest $r, User $maker, User $approver): string
    {
        $payment = Payment::query()->findOrFail($r->subject_id);
        $p = $r->payload;

        return $this->payments->refund($payment, Money::cents($p['amount']), $p['method'] ?? $payment->method, $r->reason, $maker, $approver)->id;
    }

    private function pending(ApprovalRequest $request): ApprovalRequest
    {
        $request = ApprovalRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();
        if ($request->status !== 'pending') {
            throw new LabRuleViolation("This request is already {$request->status}.", 'request_decided', 409);
        }

        return $request;
    }

    private function assertRefundable(Payment $payment, int $amountCents): void
    {
        $left = Money::cents($payment->amount) - Money::cents(DB::table('refunds')->forCompany()->where('payment_id', $payment->id)->sum('amount'));
        if ($payment->status !== 'posted' || $amountCents <= 0 || $amountCents > $left) {
            throw new LabRuleViolation('This refund is not possible for that payment.', 'refund_exceeds', 422, ['refundable' => Money::fmt(max(0, $left))]);
        }
    }

    private function assertDiscountable(Invoice $invoice, string $kind, array $payload): void
    {
        if (! in_array($invoice->status, ['issued', 'partially_paid', 'paid'], true)) {
            throw new LabRuleViolation("A {$invoice->status} invoice cannot be discounted.", 'invoice_not_open');
        }
        $amount = $kind === 'waiver' ? Money::cents($payload['amount'] ?? 0) : ($payload['mode'] === 'percent' ? (int) round($this->discountBase($invoice) * (float) $payload['value'] / 100) : Money::cents($payload['value'] ?? 0));
        if ($amount <= 0 || $amount > $this->discountBase($invoice)) {
            throw new LabRuleViolation('The amount is more than what is left to discount.', 'discount_exceeds', 422, ['available' => Money::fmt($this->discountBase($invoice))]);
        }
    }

    /** What can still be discounted: test/package lines minus what is already discounted. */
    private function discountBase(Invoice $invoice): int
    {
        return Money::cents(DB::table('invoice_items')->forCompany()->where('invoice_id', $invoice->id)->whereNotNull('order_item_id')->selectRaw('COALESCE(SUM(round(quantity * unit_price, 2) - discount_amount), 0) AS room')->value('room'));
    }
}
