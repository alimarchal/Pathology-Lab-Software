<?php

namespace App\Services\Lab;

use App\Exceptions\LabRuleViolation;
use App\Models\Billing\ApprovalRequest;
use App\Models\Order\HomeCollectionVisit;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Party\CollectionCentre;
use App\Models\Party\CorporateClient;
use App\Models\Party\Patient;
use App\Models\Party\Referrer;
use App\Models\Platform\Setting;
use App\Models\User;
use App\Services\Appointments\AppointmentAdvanceService;
use App\Services\Catalog\MissingPrices;
use App\Services\DiscountAuthority;
use App\Services\Insurance\InsuranceOrderService;
use App\Services\NumberSequenceService;
use App\Support\Lab\LabSettings;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Order lifecycle. create() is ONE database transaction: order, lines (package expansion), invoice, discount/coupon, payments,
 * samples + barcodes, home-collection visit and commission accrual either all exist or none do (numbers roll back with it).
 */
class OrderService
{
    public function __construct(
        private PricingService $pricing, private InvoiceService $invoices, private PaymentService $payments, private CouponService $coupons,
        private CommissionService $commissions, private SampleService $samples, private OrderStatusSync $status, private NumberSequenceService $numbers,
        private DiscountAuthority $authority, private ApprovalRequestService $approvals, private ReceiptBuilder $receipts, private LabAudit $audit,
        private CurrentTenant $tenant, private RepeatTestLookup $repeats, private AppointmentAdvanceService $advances,
        private InsuranceOrderService $insurance,
    ) {}

    /**
     * @param  array<string, mixed>  $d  validated StoreOrderRequest data
     * @return array<string, mixed>
     */
    public function create(array $d, User $by): array
    {
        $branchId = $this->tenant->branchId() ?? throw new LabRuleViolation('Pick a branch before creating an order.', 'branch_required');

        return DB::transaction(function () use ($d, $by, $branchId) {
            $patient = Patient::query()->findOrFail($d['patient_id']);
            $referrer = ! empty($d['referrer_id']) ? Referrer::query()->where('is_active', true)->findOrFail($d['referrer_id']) : null;
            $corporate = ! empty($d['corporate_client_id']) ? CorporateClient::query()->where('is_active', true)->findOrFail($d['corporate_client_id']) : null;
            $centre = ! empty($d['collection_centre_id']) ? CollectionCentre::query()->where('is_active', true)->findOrFail($d['collection_centre_id']) : null;
            $priority = $d['priority'] ?? 'routine';
            $home = $d['home_collection'] ?? null;

            $priceListId = $this->pricing->resolvePriceListId($d['price_list_id'] ?? null, $corporate, $centre, $referrer);
            $basket = $this->pricing->basket($d['items'], $priceListId, $patient->sex, [], $by, strict: true);
            $lines = $basket['lines'];

            // insured order: the panel's contract prices replace the standard prices, and the insurer's share is split off the invoice below
            $insurancePlan = null;
            if (! empty($d['insurance'])) {
                $this->assertInsurable($by, $corporate, $d);
                $insurancePlan = $this->insurance->plan($d['insurance'], $patient->id, $lines, $this->insurance->today());
                $lines = $this->insurance->applyPrices($insurancePlan, $lines);
            }
            $baseCents = array_sum(array_column($lines, 'price_cents'));
            $visitCents = $home ? Money::cents($home['visit_charge'] ?? Setting::lookup('home_collection.charge', 0)) : 0;

            // ---- discounts are validated BEFORE anything is written
            $couponEval = null;
            if (! empty($d['coupon_code'])) {
                $couponEval = $this->coupons->evaluate($d['coupon_code'], [
                    'patient_id' => $patient->id, 'referrer_id' => $referrer?->id, 'corporate_client_id' => $corporate?->id, 'base_cents' => $baseCents,
                    'lines' => array_map(fn ($l) => ['type' => $l['type'], 'id' => $l['id'], 'price_cents' => $l['price_cents']], $lines),
                ], lock: true);
            }
            $manual = $this->planManualDiscount($d['discount'] ?? null, $baseCents - ($couponEval['amount_cents'] ?? 0), $by);

            $netCents = $baseCents + $visitCents - ($couponEval['amount_cents'] ?? 0) - ($manual['apply'] ? $manual['amount_cents'] : 0);
            if ($corporate !== null) {
                $this->assertCreditLimit($corporate, $netCents);
            }

            // repeat-test awareness: looked up BEFORE this order exists (it must not count itself); warns, never blocks
            $repeat = $this->repeats->check($patient->id, array_map(fn ($i) => ['type' => $i['type'], 'id' => $i['id']], $d['items']));

            // ---- the order
            $orderedAt = now();
            $order = Order::create([
                'order_no' => $this->numbers->next('order', $branchId), 'patient_id' => $patient->id, 'referrer_id' => $referrer?->id, 'corporate_client_id' => $corporate?->id,
                'collection_centre_id' => $centre?->id, 'price_list_id' => $priceListId, 'priority' => $priority, 'clinical_notes' => $d['clinical_notes'] ?? null,
                'source' => $home ? 'home_collection' : ($corporate ? 'corporate' : ($centre ? 'centre' : 'walk_in')), 'ordered_at' => $orderedAt, 'created_by' => $by->getKey(),
            ]);

            [$itemRows, $leafLines, $invoiceLines] = $this->itemRows($order, $lines, $orderedAt, $priority);
            DB::table('order_items')->insert($itemRows);
            $this->recordPriceOverrides($order, $lines, $by);
            $this->auditRepeatOverride($order, $repeat, $d['repeat_note'] ?? null);

            if ($visitCents > 0) {
                $invoiceLines[] = ['order_item_id' => null, 'description' => 'Home collection charge', 'unit_cents' => $visitCents];
            }
            $invoice = $this->invoices->issueForOrder($order, $invoiceLines, $by, $corporate, $insurancePlan === null ? null : [
                'insurer_id' => $insurancePlan['ctx']->insurer_id, 'cents' => $insurancePlan['totals']['insurer'], 'credit_days' => (int) $insurancePlan['ctx']->credit_period_days,
            ]);
            $insurancePlan !== null && $this->insurance->record($order, $invoice, $insurancePlan, array_values(array_filter($itemRows, fn ($r) => $r['parent_item_id'] === null)), $by);

            // ---- discounts
            $pending = [];
            if ($couponEval !== null) {
                $coupon = $couponEval['coupon'];
                $only = $couponEval['only_line_index'] === null ? null : (string) DB::table('invoice_items')->forCompany()->where('invoice_id', $invoice->id)->where('order_item_id', $invoiceLines[$couponEval['only_line_index']]['order_item_id'])->value('id');
                $discount = $this->invoices->applyDiscount(
                    $invoice, $couponEval['amount_cents'], $coupon->kind === 'percent' ? 'percent' : 'amount', $coupon->kind === 'percent' ? (float) $coupon->value : $couponEval['amount_cents'] / 100,
                    'Coupon '.$coupon->code, $by, $by, ['source' => 'coupon', 'coupon_id' => $coupon->id], $only,
                );
                $this->coupons->redeem($coupon, $invoice->id, $patient->id, $discount->id, $couponEval['amount_cents'], $by);
            }
            if ($manual['amount_cents'] > 0) {
                if ($manual['apply']) {
                    $this->invoices->applyDiscount($invoice, $manual['amount_cents'], $manual['mode'], $manual['value'], $manual['reason'], $by, $by);
                } else {
                    $pending[] = $this->approvals->open('discount', ['mode' => $manual['mode'], 'value' => $manual['value']], $manual['reason'], $invoice->id, $by);
                }
            }

            // ---- payments
            $paid = [];
            // the advance a booking already took (a real, posted payment) is used BEFORE new money is asked for
            if (! empty($d['advance_appointment_id'])) {
                array_push($paid, ...$this->advances->applyToInvoice($d['advance_appointment_id'], $invoice, $by));
                $invoice->refresh();
            }
            foreach ($d['payments'] ?? [] as $p) {
                $paid[] = $this->payments->record($invoice, $p['method'], Money::cents($p['amount']), $by, $p['reference'] ?? null);
            }
            $invoice->refresh();

            // ---- samples (home collection: tubes stay pending until the visit)
            $collectNow = ! $home && (bool) ($d['collect_now'] ?? false) && $this->samples->numberingMode($branchId) !== 'manual'; // manual numbering: the desk scans each tube when collecting
            $tubes = $this->samples->createForLines($order->id, $branchId, $leafLines, $collectNow ? $by : null);
            $this->settleItemStatuses($order->id, $leafLines, $collectNow);

            if ($home) {
                HomeCollectionVisit::create([
                    'order_id' => $order->id, 'phlebotomist_id' => $home['phlebotomist_id'] ?? null, 'address' => $home['address'], 'city' => $home['city'] ?? null,
                    'latitude' => $home['latitude'] ?? null, 'longitude' => $home['longitude'] ?? null, 'contact_phone' => $home['contact_phone'] ?? null,
                    'scheduled_date' => $home['scheduled_date'], 'slot_start' => $home['slot_start'] ?? null, 'slot_end' => $home['slot_end'] ?? null,
                    'status' => ! empty($home['phlebotomist_id']) ? 'scheduled' : 'requested', 'visit_charge' => Money::fmt($visitCents), 'notes' => $home['notes'] ?? null,
                ]);
            }

            $this->commissions->accrueForInvoice($invoice->id);
            $this->status->refresh($order->id);

            return [
                'order' => $order->refresh(),
                'invoice' => $invoice,
                'payments' => $paid,
                'samples' => $tubes,
                'items' => $itemRows,
                'pending_approvals' => $pending,
                'warnings' => $basket['warnings'],
                'receipt' => $this->receipts->forInvoice($invoice),
                'insurance' => $insurancePlan === null ? null : $this->insurance->present($insurancePlan),
            ];
        });
    }

    /** An insured order cannot also be a corporate-account order or carry a discount: the contract price is the price. */
    private function assertInsurable(User $by, ?CorporateClient $corporate, array $d): void
    {
        $this->insurance->assertAllowed($by);
        if ($corporate !== null) {
            throw new LabRuleViolation('An order billed to insurance cannot also be billed to a corporate account.', 'insurance_corporate', 422);
        }
        if (! empty($d['coupon_code']) || ! empty($d['discount'])) {
            throw new LabRuleViolation('Discounts and coupons cannot be combined with insurance; the contract price is the price.', 'insurance_discount', 422);
        }
    }

    /**
     * A test with no price was priced at order time by someone holding orders.price_override: one audit row per line (who, which test, which price,
     * list price was 0). A manager may also keep the price as the test's price (`save_as_price`, needs price_lists.manage); that is audited as well.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function recordPriceOverrides(Order $order, array $lines, User $by): void
    {
        foreach ($lines as $line) {
            if (($line['price_source'] ?? 'list') !== 'override') {
                continue;
            }

            $saved = false;
            if (! empty($line['save_as_price'])) {
                $by->can('price_lists.manage') || throw new LabRuleViolation('You are not allowed to change test prices; untick "Save as test price" or ask a manager.', 'price_save_forbidden', 403);
                app(MissingPrices::class)->setPrice($line['test'], Money::fmt($line['price_cents']), $by, 'order_override');
                $saved = true;
            }

            $this->audit->custom($order->company_id, $order->branch_id, 'price_override', $order->getMorphClass(), $order->id, ['price' => '0.00'], [
                $line['type'].'_id' => $line['id'], $line['type'].'_code' => $line['code'], 'price' => Money::fmt($line['price_cents']), 'saved_as_test_price' => $saved, 'by' => $by->getKey(), 'order_no' => $order->order_no,
            ]);
        }
    }

    /**
     * The counter saw a repeat-test warning (inside the window, or an identical open order today) and ordered anyway: no permission is needed,
     * but the override is written to the audit log (tests, status, last done, optional note) so a supervisor can review it.
     *
     * @param  list<array<string, mixed>>  $repeat
     */
    private function auditRepeatOverride(Order $order, array $repeat, ?string $note): void
    {
        $warned = [];
        foreach ($repeat as $line) {
            foreach ($line['tests'] as $t) {
                if (in_array($t['status'], ['open_today', 'within_window'], true)) {
                    $warned[] = ['test' => $t['code'], 'status' => $t['status'], 'last_done_at' => $t['last_done_at'], 'days_ago' => $t['days_ago'], 'window_days' => $t['window_days'], 'previous_order' => $t['order_no']];
                }
            }
        }

        if ($warned !== []) {
            $this->audit->custom($order->company_id, $order->branch_id, 'repeat_test_override', $order->getMorphClass(), $order->id, null, ['tests' => $warned, 'note' => $note]);
        }
    }

    /**
     * Price an order without writing anything (the counter shows the total, the coupon effect and a discount's approval need live).
     *
     * @return array<string, mixed>
     */
    public function quote(array $d, User $by): array
    {
        return DB::transaction(function () use ($d, $by) {
            $patient = Patient::query()->findOrFail($d['patient_id']);
            $referrer = ! empty($d['referrer_id']) ? Referrer::query()->findOrFail($d['referrer_id']) : null;
            $corporate = ! empty($d['corporate_client_id']) ? CorporateClient::query()->findOrFail($d['corporate_client_id']) : null;
            $centre = ! empty($d['collection_centre_id']) ? CollectionCentre::query()->findOrFail($d['collection_centre_id']) : null;
            $priceListId = $this->pricing->resolvePriceListId($d['price_list_id'] ?? null, $corporate, $centre, $referrer);
            $basket = $this->pricing->basket($d['items'], $priceListId, $patient->sex, [], $by);
            $insurancePlan = null;
            if (! empty($d['insurance'])) {
                $this->assertInsurable($by, $corporate, $d);
                $insurancePlan = $this->insurance->plan($d['insurance'], $patient->id, $basket['lines'], $this->insurance->today());
                $basket['lines'] = $this->insurance->applyPrices($insurancePlan, $basket['lines']);
            }
            $base = array_sum(array_column($basket['lines'], 'price_cents'));
            $visit = ! empty($d['home_collection']) ? Money::cents($d['home_collection']['visit_charge'] ?? Setting::lookup('home_collection.charge', 0)) : 0;

            $couponEval = ! empty($d['coupon_code']) ? $this->coupons->evaluate($d['coupon_code'], [
                'patient_id' => $patient->id, 'referrer_id' => $referrer?->id, 'corporate_client_id' => $corporate?->id, 'base_cents' => $base,
                'lines' => array_map(fn ($l) => ['type' => $l['type'], 'id' => $l['id'], 'price_cents' => $l['price_cents']], $basket['lines']),
            ]) : null;
            $manual = $this->planManualDiscount($d['discount'] ?? null, $base - ($couponEval['amount_cents'] ?? 0), $by);

            $disc = ($couponEval['amount_cents'] ?? 0) + ($manual['apply'] ? $manual['amount_cents'] : 0);

            return [
                'price_list_id' => $priceListId,
                'lines' => array_map(fn ($l) => ['type' => $l['type'], 'id' => $l['id'], 'code' => $l['code'], 'name' => $l['name'], 'price' => Money::fmt($l['price_cents']), 'includes' => array_map(fn ($t) => $t->name, $l['children']),
                    'price_needed' => $l['price_needed'] ?? false, 'price_source' => $l['price_source'] ?? 'list'], $basket['lines']),
                'unpriced_count' => count(array_filter($basket['lines'], fn ($l) => $l['price_needed'] ?? false)), 'can_override_price' => $by->can('orders.price_override'),
                'subtotal' => Money::fmt($base + $visit), 'coupon_discount' => Money::fmt($couponEval['amount_cents'] ?? 0),
                'manual_discount' => Money::fmt($manual['apply'] ? $manual['amount_cents'] : 0), 'discount_needs_approval' => $manual['amount_cents'] > 0 && ! $manual['apply'],
                'total' => Money::fmt($base + $visit - $disc), 'warnings' => $basket['warnings'],
                'insurance' => $insurancePlan === null ? null : $this->insurance->present($insurancePlan),
                'patient_total' => Money::fmt($base + $visit - $disc - ($insurancePlan['totals']['insurer'] ?? 0)),
            ];
        });
    }

    /** Header fields only (referrer, centre, notes, priority). Tests are changed through addItems / cancelItem. */
    public function update(Order $order, array $d, User $by): Order
    {
        return DB::transaction(function () use ($order, $d, $by) {
            $order = $this->lockEditable($order, $by);
            $changes = [];

            foreach (['clinical_notes', 'priority'] as $f) {
                if (array_key_exists($f, $d)) {
                    $changes[$f] = $d[$f];
                }
            }
            if (array_key_exists('collection_centre_id', $d)) {
                $changes['collection_centre_id'] = $d['collection_centre_id'] === null ? null : CollectionCentre::query()->where('is_active', true)->findOrFail($d['collection_centre_id'])->id;
            }
            $referrerChanged = array_key_exists('referrer_id', $d) && $d['referrer_id'] !== $order->referrer_id;
            if ($referrerChanged) {
                $changes['referrer_id'] = $d['referrer_id'] === null ? null : Referrer::query()->where('is_active', true)->findOrFail($d['referrer_id'])->id;
            }

            $order->update($changes);

            if (isset($changes['priority'])) {
                $this->retime($order);
            }
            if ($referrerChanged) {
                $invoice = $order->invoices()->first();
                if ($invoice !== null) {
                    if (DB::table('referrer_commissions as c')->forCompany()->join('invoice_items as ii', 'ii.id', '=', 'c.invoice_item_id')->where('ii.invoice_id', $invoice->id)->whereIn('c.status', ['approved', 'paid'])->exists()) {
                        throw new LabRuleViolation('Commission for this order was already approved or paid; the referrer can no longer change.', 'commission_locked');
                    }
                    $this->commissions->reassign($invoice->id);
                }
            }

            return $order->refresh();
        });
    }

    /** @param  list<array{type: string, id: string}>  $items */
    public function addItems(Order $order, array $items, User $by): array
    {
        return DB::transaction(function () use ($order, $items, $by) {
            $order = $this->lockEditable($order, $by);
            $invoice = $order->invoices()->where('status', '<>', 'void')->first() ?? throw new LabRuleViolation('This order has no open invoice.', 'invoice_not_open');
            $patient = Patient::query()->findOrFail($order->patient_id);
            $existing = DB::table('order_items')->where('order_id', $order->id)->where('status', '<>', 'cancelled')->whereNotNull('test_id')->pluck('test_id')->all();

            $basket = $this->pricing->basket($items, $order->price_list_id, $patient->sex, $existing, $by, strict: true);
            $coverage = DB::table('order_coverages')->where('company_id', $order->company_id)->where('order_id', $order->id)->where('status', 'active')->first();
            if ($coverage !== null) {
                $this->insurance->assertAllowed($by);
                $plan = $this->insurance->plan(['patient_coverage_id' => $coverage->patient_coverage_id, 'preauth_id' => $coverage->preauth_id], $order->patient_id, $basket['lines'], (string) $coverage->service_date);
                $basket['lines'] = $this->insurance->applyPrices($plan, $basket['lines']);
            }
            [$rows, $leaf, $invoiceLines] = $this->itemRows($order, $basket['lines'], now(), $order->priority, $order->ordered_at);
            DB::table('order_items')->insert($rows);
            $this->recordPriceOverrides($order, $basket['lines'], $by);
            $this->invoices->addLines($invoice, $invoiceLines);
            $coverage !== null && $this->insurance->recalculate($order, $by);

            $tubes = $this->samples->createForLines($order->id, $order->branch_id, $leaf);
            $this->settleItemStatuses($order->id, $leaf, false);
            $this->commissions->accrueForInvoice($invoice->id);
            $this->status->refresh($order->id);
            $this->audit->custom($order->company_id, $order->branch_id, 'order_items_added', $order->getMorphClass(), $order->id, null, ['count' => count($invoiceLines)]);

            return ['order' => $order->refresh(), 'invoice' => $invoice->refresh(), 'samples' => $tubes, 'warnings' => $basket['warnings']];
        });
    }

    /** Cancel one test (or a whole package) before any work started on it. */
    public function cancelItem(Order $order, OrderItem $item, string $reason, User $by): Order
    {
        return DB::transaction(function () use ($order, $item, $reason, $by) {
            $order = $this->lockEditable($order, $by);
            $item = OrderItem::query()->where('order_id', $order->id)->lockForUpdate()->findOrFail($item->getKey());

            if ($item->parent_item_id !== null) {
                throw new LabRuleViolation('Cancel the whole package, not one test inside it.', 'package_child');
            }

            $family = DB::table('order_items')->forCompany()->where('order_id', $order->id)->where(fn ($q) => $q->where('id', $item->id)->orWhere('parent_item_id', $item->id))->lockForUpdate()->get(['id', 'status']);
            if ($family->contains(fn ($i) => ! in_array($i->status, ['pending', 'sample_collected', 'cancelled'], true))) {
                throw new LabRuleViolation('Work has already started on this test; it can no longer be cancelled.', 'item_in_progress');
            }
            if (DB::table('results')->forCompany()->whereIn('order_item_id', $family->pluck('id'))->whereNotIn('status', ['pending', 'draft'])->exists()) {
                throw new LabRuleViolation('A result was already entered for this test.', 'item_in_progress');
            }

            // an insured order: the insurer's share shrinks first (the invoice may never owe the insurer more than its total)
            DB::table('order_items')->forCompany()->whereIn('id', $family->pluck('id'))->update(['status' => 'cancelled', 'updated_at' => now()]);
            $this->insurance->recalculate($order, $by);

            $invoice = $order->invoices()->where('status', '<>', 'void')->first();
            if ($invoice !== null) {
                $this->invoices->removeLine($invoice, $item->id);
                $this->commissions->cancel($invoice->id, $item->id);
            }

            $ids = $family->pluck('id');
            DB::table('results')->forCompany()->whereIn('order_item_id', $ids)->delete();
            DB::table('order_items')->forCompany()->whereIn('id', $ids)->update(['status' => 'cancelled', 'updated_at' => now()]);
            $this->detachFromSamples($ids->all());
            $this->status->refresh($order->id);
            $this->audit->custom($order->company_id, $order->branch_id, 'order_item_cancelled', $order->getMorphClass(), $order->id, ['item' => $item->id], ['reason' => $reason]);

            return $order->refresh();
        });
    }

    public function cancel(Order $order, string $reason, User $by): Order
    {
        return DB::transaction(function () use ($order, $reason, $by) {
            $order = $this->lockEditable($order, $by);

            if (DB::table('results as r')->forCompany()->join('order_items as oi', 'oi.id', '=', 'r.order_item_id')->where('oi.order_id', $order->id)->whereNotIn('r.status', ['pending', 'draft'])->exists()
                || DB::table('narrative_results as n')->forCompany()->join('order_items as oi', 'oi.id', '=', 'n.order_item_id')->where('oi.order_id', $order->id)->where('n.status', '<>', 'draft')->exists()) {
                throw new LabRuleViolation('Results were already entered; the order cannot be cancelled. Amend or refund instead.', 'results_exist');
            }

            $invoice = $order->invoices()->where('status', '<>', 'void')->lockForUpdate()->first();
            $this->insurance->cancelForOrder($order, $reason, $by); // the claim goes with the order (refused when the insurer already paid on it)
            if ($invoice !== null) {
                if (Money::cents($invoice->amount_paid) > 0) {
                    throw new LabRuleViolation('Refund the payments first, then cancel the order.', 'refund_required', 422, ['paid' => $invoice->amount_paid]);
                }
                $invoice->void($by, $reason);
                $this->commissions->cancel($invoice->id);
                $this->coupons->reverseForInvoice($invoice->id, $by);
                DB::table('waivers')->forCompany()->where('invoice_id', $invoice->id)->whereNull('revoked_at')->update(['revoked_by' => $by->getKey(), 'revoked_at' => now(), 'revoke_reason' => mb_substr('Order cancelled: '.$reason, 0, 500), 'updated_at' => now()]);
                ApprovalRequest::query()->where('subject_type', 'invoice')->where('subject_id', $invoice->id)->where('status', 'pending')->update(['status' => 'cancelled', 'decided_at' => now(), 'updated_at' => now()]);
            }

            DB::table('order_items')->forCompany()->where('order_id', $order->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            DB::table('results')->forCompany()->whereIn('order_item_id', DB::table('order_items')->forCompany()->where('order_id', $order->id)->select('id'))->delete();
            $sampleIds = DB::table('samples')->forCompany()->where('order_id', $order->id)->pluck('id');
            DB::table('sample_order_items')->forCompany()->whereIn('sample_id', $sampleIds)->delete();
            DB::table('samples')->forCompany()->whereIn('id', $sampleIds)->where('status', 'pending')->delete();
            DB::table('samples')->forCompany()->whereIn('id', $sampleIds)->whereIn('status', ['collected', 'received'])->update(['status' => 'disposed', 'updated_at' => now()]);
            DB::table('home_collection_visits')->forCompany()->where('order_id', $order->id)->whereNotIn('status', ['collected', 'failed', 'cancelled'])->update(['status' => 'cancelled', 'updated_at' => now()]);

            $order->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $by->getKey(), 'cancel_reason' => mb_substr($reason, 0, 255)])->save();

            return $order->refresh();
        });
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{amount_cents: int, mode: string, value: float, reason: string, apply: bool} */
    private function planManualDiscount(?array $discount, int $remainingCents, User $by): array
    {
        $none = ['amount_cents' => 0, 'mode' => 'amount', 'value' => 0.0, 'reason' => '', 'apply' => false];
        if ($discount === null || (float) ($discount['value'] ?? 0) <= 0) {
            return $none;
        }
        if (! $by->can('discounts.apply')) {
            throw new LabRuleViolation('You are not allowed to give discounts.', 'discount_forbidden', 403);
        }

        $mode = $discount['mode'];
        $value = (float) $discount['value'];
        $amount = $mode === 'percent' ? (int) round($remainingCents * $value / 100) : Money::cents($value);
        if ($amount <= 0 || $amount > $remainingCents) {
            throw new LabRuleViolation('The discount is larger than the order total.', 'discount_exceeds', 422, ['available' => Money::fmt($remainingCents)]);
        }

        $percent = $remainingCents > 0 ? round($amount / $remainingCents * 100, 2) : 0.0;
        $needsApproval = ! $by->can('discounts.approve') && $this->authority->needsApproval($by, $percent, $amount / 100);

        return ['amount_cents' => $amount, 'mode' => $mode, 'value' => $value, 'reason' => (string) $discount['reason'], 'apply' => ! $needsApproval];
    }

    private function assertCreditLimit(CorporateClient $corporate, int $newCents): void
    {
        $limit = Money::cents($corporate->credit_limit);
        if ($limit <= 0) {
            return; // 0 = no limit configured
        }
        $outstanding = Money::cents(DB::table('invoices')->where('company_id', $corporate->company_id)->where('corporate_client_id', $corporate->id)->whereIn('status', ['issued', 'partially_paid'])->sum('balance'));
        if ($outstanding + $newCents > $limit) {
            throw new LabRuleViolation('This order would exceed the corporate client\'s credit limit.', 'credit_limit', 422, ['limit' => Money::fmt($limit), 'outstanding' => Money::fmt($outstanding)]);
        }
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: Collection<int, object>, 2: list<array<string, mixed>>} item rows, leaf test lines, invoice lines
     */
    private function itemRows(Order $order, array $lines, Carbon $at, string $priority, ?Carbon $orderedAt = null): array
    {
        $rows = [];
        $leaf = collect();
        $invoiceLines = [];
        $base = $orderedAt ?? $at;

        foreach ($lines as $line) {
            $id = Str::uuid7()->toString();
            $isPackage = $line['type'] === 'package';
            $rows[] = $this->itemRow($order, $id, null, $line['type'], $line['type'] === 'test' ? $line['id'] : null, $isPackage ? $line['id'] : null, $line['price_cents'], $isPackage ? null : $line['test']->tat_hours, $base, $priority);
            $invoiceLines[] = ['order_item_id' => $id, 'description' => $line['name'], 'unit_cents' => $line['price_cents']];

            if ($isPackage) {
                foreach ($line['children'] as $test) {
                    $childId = Str::uuid7()->toString();
                    $rows[] = $this->itemRow($order, $childId, $id, 'test', $test->id, null, 0, $test->tat_hours, $base, $priority);
                    $leaf->push((object) ['order_item_id' => $childId, 'test' => $test]);
                }
            } else {
                $leaf->push((object) ['order_item_id' => $id, 'test' => $line['test']]);
            }
        }

        return [$rows, $leaf, $invoiceLines];
    }

    private function itemRow(Order $order, string $id, ?string $parent, string $type, ?string $testId, ?string $packageId, int $priceCents, ?int $tatHours, Carbon $base, string $priority): array
    {
        $cap = config("lab.priority_tat_hours.{$priority}");
        $hours = $tatHours === null ? null : ($cap === null ? $tatHours : min($tatHours, (int) $cap));

        return [
            'id' => $id, 'company_id' => $order->company_id, 'order_id' => $order->id, 'parent_item_id' => $parent, 'item_type' => $type, 'test_id' => $testId, 'package_id' => $packageId,
            'list_price' => Money::fmt($priceCents), 'discount_amount' => 0, 'status' => 'pending', 'tat_due_at' => $hours === null ? null : $base->copy()->addHours($hours), 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    /** Lines that need no tube are ready immediately; collected-now lines follow their tube. */
    private function settleItemStatuses(string $orderId, Collection $leaf, bool $collectedNow): void
    {
        $noTube = $leaf->filter(fn ($l) => $l->test->sample_type_id === null)->pluck('order_item_id')->all();
        $tubed = $leaf->filter(fn ($l) => $l->test->sample_type_id !== null)->pluck('order_item_id')->all();

        if ($noTube !== []) {
            DB::table('order_items')->forCompany()->whereIn('id', $noTube)->update(['status' => 'sample_collected']);
        }
        if ($collectedNow && $tubed !== []) {
            DB::table('order_items')->forCompany()->whereIn('id', $tubed)->update(['status' => 'sample_collected']);
        }
    }

    private function retime(Order $order): void
    {
        $items = DB::table('order_items as oi')->forCompany()->join('tests as t', 't.id', '=', 'oi.test_id')->where('oi.order_id', $order->id)->whereIn('oi.status', ['pending', 'sample_collected', 'in_progress'])->get(['oi.id', 't.tat_hours']);
        $cap = config("lab.priority_tat_hours.{$order->priority}");
        foreach ($items as $i) {
            $hours = $cap === null ? (int) $i->tat_hours : min((int) $i->tat_hours, (int) $cap);
            DB::table('order_items')->forCompany()->where('id', $i->id)->update(['tat_due_at' => $order->ordered_at->copy()->addHours($hours)]);
        }
    }

    /** @param  list<string>  $itemIds */
    private function detachFromSamples(array $itemIds): void
    {
        $sampleIds = DB::table('sample_order_items')->forCompany()->whereIn('order_item_id', $itemIds)->pluck('sample_id')->unique();
        DB::table('sample_order_items')->forCompany()->whereIn('order_item_id', $itemIds)->delete();
        $empty = DB::table('samples as s')->forCompany()->whereIn('s.id', $sampleIds)->whereNotExists(fn ($q) => $q->selectRaw('1')->from('sample_order_items as x')->whereColumn('x.sample_id', 's.id'))->pluck('s.id');
        if ($empty->isNotEmpty()) {
            DB::table('samples')->forCompany()->whereIn('id', $empty)->where('status', 'pending')->delete();
        }
    }

    /** Row lock + rules shared by every edit: not cancelled/completed, and inside the edit window unless the user may void invoices. */
    private function lockEditable(Order $order, User $by): Order
    {
        $order = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

        if (in_array($order->status, ['cancelled', 'completed'], true)) {
            throw new LabRuleViolation("A {$order->status} order cannot be changed.", 'order_locked', 409);
        }

        $hours = (int) LabSettings::get('orders.edit_hours', 24);
        if ($hours > 0 && $order->created_at->lt(now()->subHours($hours)) && ! $by->can('invoices.void')) {
            throw new LabRuleViolation("This order is older than {$hours} hours; only a manager can change it.", 'edit_window_closed', 403);
        }

        return $order;
    }
}
