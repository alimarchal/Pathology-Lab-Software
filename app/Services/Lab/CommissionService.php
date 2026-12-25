<?php

namespace App\Services\Lab;

use App\Events\Accounting\AccountingSourceChanged;
use App\Exceptions\LabRuleViolation;
use App\Models\Billing\CommissionPayout;
use App\Models\Platform\Setting;
use App\Models\User;
use App\Services\Accounting\LedgerChainService;
use App\Services\NumberSequenceService;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Referrer commission. Accrued per invoice line when an order is invoiced; the basis is the line NET of discounts/coupons/waivers
 * by default (setting `commission.basis` = net|gross; without the setting each rule's own basis applies). Rule precedence:
 * test > department > all (newest effective_from among equals). Paid out in a payout run that locks the rows so nothing is paid twice.
 */
class CommissionService
{
    public function __construct(private CurrentTenant $tenant, private NumberSequenceService $numbers) {}

    public function accrueForInvoice(string $invoiceId): int
    {
        $company = (string) $this->tenant->companyId();
        $head = DB::table('invoices as i')->join('orders as o', 'o.id', '=', 'i.order_id')
            ->where('i.company_id', $company)->where('i.id', $invoiceId)->first(['o.referrer_id', 'o.ordered_at']);
        if ($head === null || $head->referrer_id === null) {
            return 0;
        }

        $rules = DB::table('referrer_commission_rules')->where('company_id', $company)->where('referrer_id', $head->referrer_id)->where('is_active', true)->whereNull('deleted_at')
            ->whereDate('effective_from', '<=', $head->ordered_at)->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $head->ordered_at))
            ->orderByDesc('effective_from')->get();
        if ($rules->isEmpty()) {
            return 0;
        }

        $lines = $this->lines($invoiceId);
        $rows = [];
        foreach ($lines as $l) {
            $rule = $this->ruleFor($rules, $l);
            if ($rule === null) {
                continue;
            }
            $basis = $this->basisCents($l, $rule->basis);
            $amount = $this->amount($rule->rate_type, (float) $rule->rate, $basis);
            if ($amount <= 0) {
                continue;
            }
            $rows[] = [
                'id' => Str::uuid7()->toString(), 'company_id' => $company, 'referrer_id' => $head->referrer_id, 'invoice_item_id' => $l->invoice_item_id, 'rule_id' => $rule->id,
                'basis_amount' => Money::fmt($basis), 'rate_type' => $rule->rate_type, 'rate' => $rule->rate, 'commission_amount' => Money::fmt($amount), 'status' => 'accrued',
                'accrued_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ];
        }

        $inserted = $rows === [] ? 0 : DB::table('referrer_commissions')->insertOrIgnore($rows);
        $inserted > 0 && $this->announce($invoiceId);

        return $inserted;
    }

    /** After discounts/waivers/lines change: re-price the still-accrued rows (approved/paid rows are frozen). */
    public function recalculateInvoice(string $invoiceId): void
    {
        $company = (string) $this->tenant->companyId();
        $commissions = DB::table('referrer_commissions as c')->join('invoice_items as ii', 'ii.id', '=', 'c.invoice_item_id')
            ->where('c.company_id', $company)->where('ii.invoice_id', $invoiceId)->where('c.status', 'accrued')
            ->get(['c.id', 'c.invoice_item_id', 'c.rate_type', 'c.rate', 'c.basis_amount', 'c.commission_amount', 'c.rule_id']);
        if ($commissions->isEmpty()) {
            return;
        }

        $byItem = $this->lines($invoiceId)->keyBy('invoice_item_id');
        $ruleBasis = DB::table('referrer_commission_rules')->forCompany()->whereIn('id', $commissions->pluck('rule_id')->filter()->all())->pluck('basis', 'id');

        foreach ($commissions as $c) {
            $line = $byItem[$c->invoice_item_id] ?? null;
            if ($line === null) {
                continue;
            }
            $basis = $this->basisCents($line, $ruleBasis[$c->rule_id] ?? 'net');
            $amount = $this->amount($c->rate_type, (float) $c->rate, $basis);
            if (Money::cents($c->basis_amount) !== $basis || Money::cents($c->commission_amount) !== $amount) {
                DB::table('referrer_commissions')->forCompany()->where('id', $c->id)->update(['basis_amount' => Money::fmt($basis), 'commission_amount' => Money::fmt($amount), 'updated_at' => now()]);
                $this->announce($invoiceId);
            }
        }
    }

    /** Order/invoice cancelled or a line removed: accrued rows are cancelled (paid rows stay and need a manual clawback). */
    public function cancel(string $invoiceId, ?string $orderItemId = null): int
    {
        $ids = DB::table('referrer_commissions as c')->join('invoice_items as ii', 'ii.id', '=', 'c.invoice_item_id')
            ->where('c.company_id', $this->tenant->companyId())->where('ii.invoice_id', $invoiceId)->whereIn('c.status', ['accrued', 'approved'])
            ->when($orderItemId, fn ($q) => $q->where('ii.order_item_id', $orderItemId))->pluck('c.id');

        $cancelled = $ids->isEmpty() ? 0 : DB::table('referrer_commissions')->forCompany()->whereIn('id', $ids)->update(['status' => 'cancelled', 'updated_at' => now()]);
        $cancelled > 0 && $this->announce($invoiceId);

        return $cancelled;
    }

    /** Accounting mirrors the commission accrued on an invoice: tell it the invoice's commission changed (raw writes fire no model events). */
    private function announce(string $invoiceId): void
    {
        event(new AccountingSourceChanged((string) $this->tenant->companyId(), 'invoice', $invoiceId));
    }

    /** Referrer changed on an order: move the not-yet-approved accruals to the new referrer. */
    public function reassign(string $invoiceId): void
    {
        $this->cancel($invoiceId);
        $this->accrueForInvoice($invoiceId);
    }

    /** @return array{referrer_id: string, from: string, to: string, count: int, total: string, rows: list<array<string, mixed>>} */
    public function preview(string $referrerId, string $from, string $to): array
    {
        $rows = $this->payable($referrerId, $from, $to)->get(['c.id', 'c.commission_amount', 'c.basis_amount', 'c.accrued_at', 'ii.description', 'ii.invoice_id']);

        return [
            'referrer_id' => $referrerId, 'from' => $from, 'to' => $to, 'count' => $rows->count(),
            'total' => Money::fmt($rows->sum(fn ($r) => Money::cents($r->commission_amount))),
            'rows' => $rows->take(500)->map(fn ($r) => (array) $r)->all(),
        ];
    }

    public function payout(string $referrerId, string $from, string $to, string $method, User $by, ?string $reference = null, ?string $notes = null): CommissionPayout
    {
        $branch = $this->tenant->branchId() ?? throw new LabRuleViolation('Pick a branch before paying commission.', 'branch_required');

        return DB::transaction(function () use ($referrerId, $from, $to, $method, $by, $reference, $notes, $branch) {
            app(LedgerChainService::class)->queue();
            $rows = $this->payable($referrerId, $from, $to)->lockForUpdate()->get(['c.id', 'c.commission_amount']);
            if ($rows->isEmpty()) {
                throw new LabRuleViolation('There is no commission to pay for this referrer in the period.', 'nothing_to_pay');
            }

            $total = $rows->sum(fn ($r) => Money::cents($r->commission_amount));
            $payout = CommissionPayout::create([
                'payout_no' => $this->numbers->next('commission_payout', $branch), 'branch_id' => $branch, 'referrer_id' => $referrerId, 'period_from' => $from, 'period_to' => $to,
                'total_amount' => Money::fmt($total), 'method' => $method, 'status' => 'paid', 'paid_at' => now(), 'paid_by' => $by->getKey(), 'reference' => $reference, 'notes' => $notes,
                // cash leaves the drawer that is open now: the shift's expected cash must know (see ShiftService::otherCash)
                'shift_id' => $method === 'cash' ? app(ShiftService::class)->drawerShiftId($by, $branch) : null,
            ]);
            DB::table('referrer_commissions')->forCompany()->whereIn('id', $rows->pluck('id'))->update(['status' => 'paid', 'payout_id' => $payout->id, 'updated_at' => now()]);

            return $payout->refresh();
        });
    }

    private function payable(string $referrerId, string $from, string $to)
    {
        return DB::table('referrer_commissions as c')->join('invoice_items as ii', 'ii.id', '=', 'c.invoice_item_id')
            ->where('c.company_id', $this->tenant->companyId())->where('c.referrer_id', $referrerId)->whereIn('c.status', ['accrued', 'approved'])->whereNull('c.payout_id')
            ->whereBetween('c.accrued_at', [Carbon::parse($from)->startOfDay(), Carbon::parse($to)->endOfDay()])->orderBy('c.accrued_at');
    }

    /** @return Collection<int, object> */
    private function lines(string $invoiceId)
    {
        return DB::table('invoice_items as ii')->join('order_items as oi', 'oi.id', '=', 'ii.order_item_id')->leftJoin('tests as t', 't.id', '=', 'oi.test_id')
            ->where('ii.company_id', $this->tenant->companyId())->where('ii.invoice_id', $invoiceId)
            ->get(['ii.id as invoice_item_id', 'ii.quantity', 'ii.unit_price', 'ii.discount_amount', 'oi.test_id', 'oi.package_id', 't.department_id']);
    }

    private function ruleFor($rules, object $line): ?object
    {
        $match = fn (string $scope, callable $pred) => $rules->first(fn ($r) => $r->scope === $scope && $pred($r));

        return ($line->test_id !== null ? $match('test', fn ($r) => $r->test_id === $line->test_id) : null)
            ?? ($line->department_id !== null ? $match('department', fn ($r) => $r->department_id === $line->department_id) : null)
            ?? $match('all', fn () => true);
    }

    private function basisCents(object $line, string $ruleBasis): int
    {
        $gross = Money::cents((float) $line->quantity * (float) $line->unit_price);
        $basis = Setting::lookup('commission.basis') ?? $ruleBasis;

        return $basis === 'gross' ? $gross : max(0, $gross - Money::cents($line->discount_amount));
    }

    private function amount(string $type, float $rate, int $basisCents): int
    {
        return $type === 'percent' ? (int) round($basisCents * $rate / 100) : (int) round($rate * 100);
    }
}
