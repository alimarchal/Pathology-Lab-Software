<?php

namespace App\Services\Insurance;

use App\Exceptions\LabRuleViolation;
use App\Models\Billing\Invoice;
use App\Models\Insurance\Claim;
use App\Models\Insurance\OrderCoverage;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\Lab\LabAudit;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Insurance at the counter. Given a patient's coverage and the tests being ordered it works out, in integer cents, what the panel agreement
 * prices each test at, which tests are covered, what the patient pays (copay, excluded tests, anything above the limit) and what the insurer owes.
 * The order then carries the contract prices; the invoice carries the insurer's share (so the counter only collects the patient share) and a draft
 * claim is opened for the insurer's part. Nothing here knows about accounting: the invoice posts itself.
 */
class InsuranceOrderService
{
    public function __construct(
        private readonly CoverageService $coverages, private readonly PanelPricing $pricing, private readonly ClaimService $claims,
        private readonly CurrentTenant $tenant, private readonly LabAudit $audit,
    ) {}

    /** Today in the lab's own time zone. */
    public function today(): string
    {
        return $this->claims->today((string) $this->tenant->companyId());
    }

    /** The order screen may only use insurance when the lab switched it on and this user may. */
    public function assertAllowed(User $by): void
    {
        $company = (string) $this->tenant->companyId();
        if (! InsuranceSettings::enabled($company)) {
            throw new LabRuleViolation('Insurance is switched off for this lab.', 'insurance_disabled', 403);
        }
        if (! $by->can('insurance.view')) {
            throw new LabRuleViolation('You are not allowed to bill an order to insurance.', 'insurance_forbidden', 403);
        }
    }

    /**
     * @param  array{patient_coverage_id: string, preauth_id?: ?string}  $input
     * @param  list<array<string, mixed>>  $lines  PricingService basket lines at STANDARD prices
     * @param  list<int>|null  $fixedPrices  keep these (cents) instead of looking prices up again (re-splitting an existing order)
     * @return array<string, mixed>
     */
    public function plan(array $input, string $patientId, array $lines, string $date, ?string $exceptOrderCoverageId = null, ?array $fixedPrices = null): array
    {
        $ctx = $this->coverages->load((string) ($input['patient_coverage_id'] ?? '')) ?? throw new LabRuleViolation('This coverage was not found.', 'coverage_not_found', 404);
        $this->coverages->assertUsable($ctx, $date, $patientId);

        $priced = $fixedPrices !== null ? ['prices' => $fixedPrices, 'basis' => 'standard'] : $this->pricing->contractPrices($ctx, $lines);
        $prices = $priced['prices'];
        $cover = $this->pricing->coverage($ctx, $lines, $prices);
        $warnings = [];

        $preauth = $this->usablePreauth($ctx, $input['preauth_id'] ?? null, $date);
        $items = $preauth === null ? collect() : DB::table('preauthorization_items')->where('company_id', $ctx->company_id ?? $this->tenant->companyId())->where('preauth_id', $preauth->id)->get();

        $calc = [];
        $statuses = [];
        foreach ($lines as $i => $l) {
            $item = $items->first(fn ($it) => ($l['type'] === 'test' ? $it->test_id : $it->package_id) === $l['id']);
            $status = match (true) {
                $item?->decision === 'rejected' => 'rejected',
                $item?->decision === 'approved' && $preauth !== null => 'approved',
                $cover[$i]['needs_preauth'] && $cover[$i]['covered'] => 'missing',
                default => 'not_required',
            };
            $statuses[$i] = $status;
            $calc[] = ['price' => $prices[$i], 'covered' => $cover[$i]['covered'], 'exclusion' => $cover[$i]['exclusion'], 'preauth' => $status];
        }

        $limits = $this->coverages->limits($ctx, $exceptOrderCoverageId);
        $cap = null;
        if ($preauth !== null) {
            $usedElsewhere = Money::cents(DB::table('order_coverages')->where('company_id', $this->tenant->companyId())->where('preauth_id', $preauth->id)->where('status', 'active')
                ->when($exceptOrderCoverageId, fn ($q) => $q->where('id', '<>', $exceptOrderCoverageId))->sum('insurer_share'));
            $cap = max(0, Money::cents($preauth->approved_amount) - $usedElsewhere);
        }

        $terms = $this->coverages->copayTerms($ctx) + ['limit' => $limits['smallest'], 'preauth_cap' => $cap];
        $split = SplitCalculator::split($calc, $terms);

        $out = [];
        foreach ($lines as $i => $l) {
            $s = $split['lines'][$i];
            $exclusion = $calc[$i]['exclusion'] ?? ($statuses[$i] === 'rejected' ? 'preauth_rejected' : null);
            if ($s['covered'] && $s['insurer'] === 0 && $split['over_limit'] > 0) {
                $exclusion = 'limit_reached';
            }
            $out[] = [
                'type' => $l['type'], 'id' => $l['id'], 'name' => $l['name'], 'standard' => (int) $l['price_cents'], 'contract' => $prices[$i], 'covered' => $s['covered'],
                'exclusion' => $s['covered'] ? ($exclusion === 'limit_reached' ? $exclusion : null) : ($exclusion ?? 'panel_rule'), 'preauth' => $statuses[$i],
                'copay' => $s['copay'], 'insurer' => $s['insurer'], 'patient' => $s['patient'],
            ];
            $statuses[$i] === 'missing' && $warnings[] = ['code' => 'preauth_missing', 'message' => "{$l['name']} needs a pre-authorisation. The patient can be billed now, but the claim cannot be sent until it is approved."];
            $statuses[$i] === 'rejected' && $warnings[] = ['code' => 'preauth_rejected', 'message' => "The insurer rejected {$l['name']}; the patient pays for it."];
        }
        foreach ($out as $o) {
            ! $o['covered'] && $o['exclusion'] === 'panel_rule' && $warnings[] = ['code' => 'not_covered', 'message' => "{$o['name']} is not covered by this plan; the patient pays for it."];
        }
        if ($split['over_limit'] > 0) {
            $warnings[] = ['code' => 'limit_reached', 'message' => 'The limit of this plan is used up. The patient pays '.Money::fmt($split['over_limit']).' above what is left.'];
        }
        if ($limits['smallest'] !== null && $limits['smallest'] === 0) {
            $warnings[] = ['code' => 'limit_exhausted', 'message' => 'Nothing is left of this member\'s limit; the insurer will pay nothing on this visit.'];
        }
        $verification = $this->coverages->lastVerification($ctx->coverage_id);
        if ($verification === null || (($verification['age_days'] ?? 0) > 30) || ($verification['result'] ?? '') !== 'active') {
            $warnings[] = ['code' => 'not_verified', 'message' => 'This coverage was not checked with the insurer recently. Verify it when you can.'];
        }

        return [
            'ctx' => $ctx, 'preauth' => $preauth, 'price_basis' => $priced['basis'], 'copay_terms' => $terms, 'limits' => $limits, 'lines' => $out, 'warnings' => $warnings, 'verification' => $verification,
            'totals' => ['billed' => $split['billed'], 'covered' => $split['covered'], 'copay' => $split['copay'], 'insurer' => $split['insurer'], 'patient' => $split['patient'], 'over_limit' => $split['over_limit']],
        ];
    }

    /** The plan as the order screen shows it (money as strings, no internals). @return array<string, mixed> */
    public function present(array $plan): array
    {
        $c = $plan['ctx'];
        $m = fn (int $v) => Money::fmt($v);

        return [
            'coverage' => ['id' => $c->coverage_id, 'insurer' => $c->insurer_name, 'insurer_id' => $c->insurer_id, 'plan' => $c->plan_name, 'panel' => $c->panel_name, 'member_no' => $c->member_no, 'policy_no' => $c->policy_no, 'credit_period_days' => (int) $c->credit_period_days],
            'price_basis' => $plan['price_basis'],
            'copay' => ['type' => $plan['copay_terms']['copay_type'], 'value' => $plan['copay_terms']['copay_type'] === 'fixed' ? $m((int) $plan['copay_terms']['copay_value']) : (string) $plan['copay_terms']['copay_value']],
            'limits' => ['remaining' => $plan['limits']['smallest'] === null ? null : $m($plan['limits']['smallest']), 'member_used' => $m($plan['limits']['member_used'])],
            'preauth' => $plan['preauth'] === null ? null : ['id' => $plan['preauth']->id, 'preauth_no' => $plan['preauth']->preauth_no, 'approval_code' => $plan['preauth']->approval_code, 'valid_until' => (string) $plan['preauth']->valid_until],
            'lines' => array_map(fn ($l) => ['type' => $l['type'], 'id' => $l['id'], 'name' => $l['name'], 'standard' => $m($l['standard']), 'contract' => $m($l['contract']), 'covered' => $l['covered'], 'exclusion' => $l['exclusion'],
                'preauth' => $l['preauth'], 'copay' => $m($l['copay']), 'insurer' => $m($l['insurer']), 'patient' => $m($l['patient'])], $plan['lines']),
            'totals' => array_map($m, $plan['totals']),
            'patient_total_cents' => $plan['totals']['patient'],
            'warnings' => $plan['warnings'],
            'verification' => $plan['verification'],
        ];
    }

    /** Re-price the basket at the panel's contract prices. Returns the lines with price_cents replaced (the standard price is kept as standard_cents). */
    public function applyPrices(array $plan, array $lines): array
    {
        foreach ($lines as $i => $l) {
            $lines[$i]['standard_cents'] = $l['price_cents'];
            $lines[$i]['price_cents'] = $plan['lines'][$i]['contract'];
        }

        return $lines;
    }

    /**
     * Store the coverage of a freshly billed order and open its draft claim. Run inside the order transaction, after the invoice and its items exist.
     *
     * @param  list<array<string, mixed>>  $itemRows  top-level order item rows in the same order as the plan lines
     */
    public function record(Order $order, Invoice $invoice, array $plan, array $itemRows, User $by): OrderCoverage
    {
        $t = $plan['totals'];
        $c = $plan['ctx'];
        $cov = new OrderCoverage([
            'order_id' => $order->id, 'invoice_id' => $invoice->id, 'patient_coverage_id' => $c->coverage_id, 'preauth_id' => $plan['preauth']?->id, 'service_date' => Carbon::parse($order->ordered_at)->toDateString(),
            'price_basis' => $plan['price_basis'], 'copay_type' => $plan['copay_terms']['copay_type'], 'copay_value' => $plan['copay_terms']['copay_type'] === 'fixed' ? Money::fmt((int) $plan['copay_terms']['copay_value']) : $plan['copay_terms']['copay_value'],
            'billed_total' => Money::fmt($t['billed']), 'copay_total' => Money::fmt($t['copay']), 'over_limit_amount' => Money::fmt($t['over_limit']), 'insurer_share' => Money::fmt($t['insurer']), 'patient_share' => Money::fmt($t['patient']), 'created_by' => $by->getKey(),
        ]);
        $cov->forceFill(['status' => 'active', 'branch_id' => $order->branch_id])->save();

        $claimLines = [];
        $rows = [];
        foreach ($plan['lines'] as $i => $l) {
            $id = Str::uuid7()->toString();
            $rows[] = ['id' => $id, 'company_id' => $order->company_id, 'order_coverage_id' => $cov->id, 'order_item_id' => $itemRows[$i]['id'], 'test_id' => $l['type'] === 'test' ? $l['id'] : null,
                'package_id' => $l['type'] === 'package' ? $l['id'] : null, 'description' => mb_substr($l['name'], 0, 255), 'standard_price' => Money::fmt($l['standard']), 'contract_price' => Money::fmt($l['contract']),
                'coverage' => $l['covered'] ? 'covered' : 'excluded', 'exclusion_reason' => $l['covered'] ? null : ($l['exclusion'] ?? 'panel_rule'), 'preauth_status' => $l['preauth'],
                'copay_amount' => Money::fmt($l['copay']), 'insurer_amount' => Money::fmt($l['insurer']), 'patient_amount' => Money::fmt($l['patient'])];
            $l['insurer'] > 0 && $claimLines[] = ['coverage_line_id' => $id, 'description' => $l['name'], 'amount' => $l['insurer']];
        }
        DB::table('order_coverage_lines')->insert($rows);

        $this->claims->createDraft($cov, (int) $c->submission_window_days, $claimLines, $by, $c->insurer_id, $order->patient_id);
        $this->audit->custom($order->company_id, $order->branch_id, 'order_billed_to_insurance', $order->getMorphClass(), $order->id, null, ['insurer' => $c->insurer_name, 'insurer_share' => $t['insurer'] / 100, 'patient_share' => $t['patient'] / 100]);

        return $cov;
    }

    /**
     * The tests of an insured order changed (added / cancelled): split again at the prices already on the order, move the insurer share of the
     * invoice and of the draft claim. Refused once the claim left the lab or when the patient already paid more than the new patient share.
     */
    public function recalculate(Order $order, User $by): void
    {
        $oc = OrderCoverage::query()->where('order_id', $order->id)->where('status', 'active')->lockForUpdate()->first();
        if ($oc === null) {
            return;
        }
        $claim = DB::table('claims')->where('company_id', $oc->company_id)->where('order_coverage_id', $oc->id)->where('status', '<>', 'cancelled')->lockForUpdate()->first();
        if ($claim !== null && ! in_array($claim->status, ['draft', 'ready'], true)) {
            throw new LabRuleViolation("The claim {$claim->claim_no} was already sent to the insurer. Cancel the order to withdraw it, or ask the insurer to amend it.", 'claim_locked', 409, ['claim_no' => $claim->claim_no]);
        }

        $items = DB::table('order_items as oi')
            ->join('invoice_items as ii', fn ($j) => $j->on('ii.order_item_id', '=', 'oi.id')->on('ii.company_id', '=', 'oi.company_id'))
            ->leftJoin('tests as t', fn ($j) => $j->on('t.id', '=', 'oi.test_id')->on('t.company_id', '=', 'oi.company_id'))
            ->where('oi.company_id', $oc->company_id)->where('oi.order_id', $order->id)->whereNull('oi.parent_item_id')->where('oi.status', '<>', 'cancelled')->where('ii.invoice_id', $oc->invoice_id)
            ->orderBy('oi.created_at')->orderBy('oi.id')->get(['oi.id', 'oi.test_id', 'oi.package_id', 'ii.description', 'ii.unit_price', 't.department_id']);
        $lines = $items->map(fn ($i) => ['type' => $i->test_id !== null ? 'test' : 'package', 'id' => $i->test_id ?? $i->package_id, 'name' => $i->description, 'price_cents' => Money::cents($i->unit_price), 'test' => (object) ['department_id' => $i->department_id]])->all();

        $plan = $lines === [] ? null : $this->plan(['patient_coverage_id' => $oc->patient_coverage_id, 'preauth_id' => $oc->preauth_id], $order->patient_id, $lines, (string) $oc->service_date->toDateString(), $oc->id, array_column($lines, 'price_cents'));
        $t = $plan['totals'] ?? ['billed' => 0, 'covered' => 0, 'copay' => 0, 'insurer' => 0, 'patient' => 0, 'over_limit' => 0];

        $invoice = Invoice::query()->whereKey($oc->invoice_id)->lockForUpdate()->firstOrFail();
        // what the invoice will total once the cancelled tests are gone (their lines may still be on it): kept tests + lines that belong to no test (home collection)
        $keptTotal = Money::cents(DB::table('invoice_items')->where('company_id', $oc->company_id)->where('invoice_id', $oc->invoice_id)
            ->where(fn ($q) => $q->whereNull('order_item_id')->orWhereIn('order_item_id', $items->pluck('id')->all() ?: [Str::uuid7()->toString()]))->sum(DB::raw('quantity * unit_price')));
        $patientOwes = $keptTotal - Money::cents($invoice->discount_total) + Money::cents($invoice->tax_total) - $t['insurer'];
        if ($patientOwes < Money::cents($invoice->amount_paid)) {
            throw new LabRuleViolation('The patient already paid more than their new share. Refund '.Money::fmt(Money::cents($invoice->amount_paid) - $patientOwes).' first.', 'refund_required', 422, ['refundable' => Money::fmt(Money::cents($invoice->amount_paid) - $patientOwes)]);
        }

        $company = $oc->company_id;
        $keep = [];
        foreach ($items as $i => $item) {
            $l = $plan['lines'][$i];
            $keep[] = $item->id;
            $values = ['contract_price' => Money::fmt($l['contract']), 'coverage' => $l['covered'] ? 'covered' : 'excluded', 'exclusion_reason' => $l['covered'] ? null : ($l['exclusion'] ?? 'panel_rule'), 'preauth_status' => $l['preauth'],
                'copay_amount' => Money::fmt($l['copay']), 'insurer_amount' => Money::fmt($l['insurer']), 'patient_amount' => Money::fmt($l['patient'])];
            $existing = DB::table('order_coverage_lines')->where('company_id', $company)->where('order_coverage_id', $oc->id)->where('order_item_id', $item->id)->first();
            if ($existing === null) {
                $lineId = Str::uuid7()->toString();
                DB::table('order_coverage_lines')->insert(['id' => $lineId, 'company_id' => $company, 'order_coverage_id' => $oc->id, 'order_item_id' => $item->id, 'test_id' => $item->test_id, 'package_id' => $item->package_id,
                    'description' => mb_substr($item->description, 0, 255), 'standard_price' => $values['contract_price']] + $values);
            } else {
                $lineId = $existing->id;
                DB::table('order_coverage_lines')->forCompany()->where('id', $lineId)->update($values);
            }
            if ($claim !== null) {
                $cl = DB::table('claim_lines')->where('company_id', $company)->where('order_coverage_line_id', $lineId)->first();
                if ($l['insurer'] > 0 && $cl === null) {
                    DB::table('claim_lines')->insert(['id' => Str::uuid7()->toString(), 'company_id' => $company, 'claim_id' => $claim->id, 'order_coverage_line_id' => $lineId, 'description' => mb_substr($item->description, 0, 255), 'billed_amount' => Money::fmt($l['insurer'])]);
                } elseif ($l['insurer'] > 0) {
                    DB::table('claim_lines')->forCompany()->where('id', $cl->id)->update(['billed_amount' => Money::fmt($l['insurer'])]);
                } elseif ($cl !== null) {
                    DB::table('claim_lines')->forCompany()->where('id', $cl->id)->delete();
                }
            }
        }

        $gone = DB::table('order_coverage_lines')->where('company_id', $company)->where('order_coverage_id', $oc->id)->whereNotIn('order_item_id', $keep ?: [Str::uuid7()->toString()])->pluck('id');
        if ($gone->isNotEmpty()) {
            DB::table('claim_lines')->where('company_id', $company)->whereIn('order_coverage_line_id', $gone)->delete();
            DB::table('order_coverage_lines')->forCompany()->whereIn('id', $gone)->delete();
        }

        $oc->forceFill(['billed_total' => Money::fmt($t['billed']), 'copay_total' => Money::fmt($t['copay']), 'over_limit_amount' => Money::fmt($t['over_limit']), 'insurer_share' => Money::fmt($t['insurer']), 'patient_share' => Money::fmt($t['patient'])])->save();
        $invoice->forceFill(['insurer_share' => Money::fmt($t['insurer']), 'insurer_id' => $t['insurer'] > 0 ? $plan['ctx']->insurer_id : $invoice->insurer_id])->save();
        $this->payAwareStatus($invoice);

        if ($claim !== null) {
            $billed = $t['insurer'];
            DB::table('claims')->forCompany()->where('id', $claim->id)->update(['billed_amount' => Money::fmt($billed), 'status' => $claim->status === 'ready' ? 'draft' : $claim->status, 'ready_at' => null, 'updated_at' => now()]);
            $claim->status === 'ready' && $this->claims->event(Claim::query()->findOrFail($claim->id), 'returned_to_draft', 'ready', 'draft', $by, null, 'The tests on the order changed');
            if ($billed === 0) {
                $this->claims->cancelForOrder($oc->id, 'Nothing left for the insurer to pay', $by);
            }
        }
        $this->audit->custom($company, $order->branch_id, 'insurance_split_recalculated', $order->getMorphClass(), $order->id, null, ['insurer_share' => $t['insurer'] / 100]);
    }

    /** The order was cancelled: its claim and coverage go with it. Refused when the insurer already paid something on it. */
    public function cancelForOrder(Order $order, string $reason, User $by): void
    {
        $oc = OrderCoverage::query()->where('order_id', $order->id)->where('status', 'active')->lockForUpdate()->first();
        if ($oc === null) {
            return;
        }
        $this->claims->cancelForOrder($oc->id, $reason, $by);
        $oc->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => mb_substr($reason, 0, 255)])->save();
    }

    private function payAwareStatus(Invoice $invoice): void
    {
        $invoice->refresh();
        if (in_array($invoice->status, ['issued', 'partially_paid', 'paid'], true)) {
            $invoice->syncAmountPaid((string) $invoice->amount_paid);
        }
    }

    /** The pre-authorisation an order may lean on: the one named, else the newest usable one of this member. */
    private function usablePreauth(object $ctx, ?string $id, string $date): ?object
    {
        $company = (string) $this->tenant->companyId();
        $q = DB::table('preauthorizations')->where('company_id', $company)->where('patient_coverage_id', $ctx->coverage_id);

        if ($id !== null) {
            $p = (clone $q)->where('id', $id)->first() ?? throw new LabRuleViolation('This pre-authorisation was not found for this member.', 'preauth_not_found', 404);
            if (! in_array($p->status, ['approved', 'partially_approved'], true) || $date > substr((string) $p->valid_until, 0, 10)) {
                throw new LabRuleViolation('This pre-authorisation is '.($p->status === 'approved' || $p->status === 'partially_approved' ? 'expired' : $p->status).' and cannot be used.', 'preauth_not_usable', 422);
            }

            return $p;
        }

        return $q->whereIn('status', ['approved', 'partially_approved'])->where('valid_until', '>=', $date)->orderByDesc('decided_at')->first();
    }
}
