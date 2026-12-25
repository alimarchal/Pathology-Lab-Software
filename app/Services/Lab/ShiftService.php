<?php

namespace App\Services\Lab;

use App\Exceptions\LabRuleViolation;
use App\Models\Billing\CashierShift;
use App\Models\User;
use App\Services\Accounting\LedgerChainService;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Cashier shifts: cash may only be taken or paid out inside an open shift; closing reconciles expected vs counted cash. */
class ShiftService
{
    public function __construct(private CurrentTenant $tenant) {}

    public function open(User $user, float $openingCash = 0.0): CashierShift
    {
        $branchId = $this->tenant->branchId() ?? throw new LabRuleViolation('Pick a branch before opening a shift.', 'branch_required');

        return DB::transaction(function () use ($user, $openingCash, $branchId) {
            // the partial unique index is the hard guarantee; this gives a readable message first
            if (CashierShift::allBranches()->where('user_id', $user->getKey())->where('status', 'open')->exists()) {
                throw new LabRuleViolation('You already have an open shift. Close it before opening another.', 'shift_already_open', 409);
            }

            return CashierShift::create(['user_id' => $user->getKey(), 'branch_id' => $branchId, 'opening_cash' => $openingCash, 'opened_at' => now()])->refresh();
        });
    }

    /** The user's open shift in the CURRENT branch, or null. */
    public function current(User $user): ?CashierShift
    {
        return CashierShift::query()->where('user_id', $user->getKey())->where('status', 'open')->first();
    }

    /**
     * The shift whose drawer a cash movement outside invoices (expense, top-up, supplier or referrer payment) goes through: the user's own open shift at
     * that branch, else any open shift there (the drawer someone else is running), else null (back office, no drawer open: nothing to reconcile).
     */
    public function drawerShiftId(User $user, string $branchId): ?string
    {
        $id = CashierShift::allBranches()->where('branch_id', $branchId)->where('status', 'open')->orderByRaw('user_id = ? DESC', [$user->getKey()])->orderByDesc('opened_at')->value('id');

        return $id === null ? null : (string) $id;
    }

    /**
     * Cash that entered or left the drawer of a shift outside invoices and refunds (cents): money in and out recorded on Money in / out,
     * supplier and referrer payments paid in cash, commission payouts in cash. Without it the expected cash would not match the books.
     *
     * @return array{in: int, out: int}
     */
    public function otherCash(string $shiftId): array
    {
        $fin = DB::table('finance_entries')->forCompany()->where('shift_id', $shiftId)->where('status', 'posted')->groupBy('kind')->selectRaw('kind, SUM(amount) AS total')->pluck('total', 'kind');
        $party = DB::table('accounting_party_payments')->forCompany()->where('shift_id', $shiftId)->where('status', 'posted')->groupBy('direction')->selectRaw('direction, SUM(amount) AS total')->pluck('total', 'direction');
        $payouts = DB::table('commission_payouts')->forCompany()->where('shift_id', $shiftId)->where('status', 'paid')->sum('total_amount');

        $sum = fn (array $kinds) => array_sum(array_map(fn ($k) => Money::cents($fin[$k] ?? 0), $kinds));

        return [
            'in' => $sum(['income', 'drawer_topup', 'bank_to_cash']) + Money::cents($party['receive'] ?? 0),
            'out' => $sum(['expense', 'drawer_withdrawal', 'cash_to_bank']) + Money::cents($party['pay'] ?? 0) + Money::cents($payouts),
        ];
    }

    public function requireOpen(User $user): CashierShift
    {
        return $this->current($user) ?? throw new LabRuleViolation('Open a cashier shift before taking or paying cash.', 'shift_required', 409);
    }

    public function close(CashierShift $shift, float $countedCash, User $by, ?string $notes = null): CashierShift
    {
        return DB::transaction(function () use ($shift, $countedCash, $by, $notes) {
            app(LedgerChainService::class)->queue();
            $shift = CashierShift::query()->whereKey($shift->getKey())->lockForUpdate()->firstOrFail();

            if ($shift->status !== 'open') {
                throw new LabRuleViolation('This shift is already closed.', 'shift_closed', 409);
            }
            if ($shift->user_id !== $by->getKey() && ! $by->can('shifts.view_all')) {
                throw new LabRuleViolation('Only the shift owner or a manager can close this shift.', 'shift_not_yours', 403);
            }

            $totals = $this->totals($shift->id);
            $other = $this->otherCash($shift->id);
            $expected = Money::cents($shift->opening_cash) + ($totals['payments']['cash'] ?? 0) - ($totals['refunds']['cash'] ?? 0) + $other['in'] - $other['out'];

            $shift->forceFill([
                'status' => 'closed', 'closed_at' => now(), 'expected_cash' => Money::fmt($expected), 'counted_cash' => Money::fmt(Money::cents($countedCash)),
                'notes' => $notes ?? $shift->notes,
            ])->save();

            return $shift->refresh();
        });
    }

    /**
     * Per-method money movement of one shift (cents).
     *
     * @return array{payments: array<string, int>, refunds: array<string, int>}
     */
    public function totals(string $shiftId): array
    {
        $payments = DB::table('payments')->forCompany()->where('shift_id', $shiftId)->where('status', 'posted')->groupBy('method')->selectRaw('method, SUM(amount) AS total')->pluck('total', 'method');
        $refunds = DB::table('refunds')->forCompany()->where('shift_id', $shiftId)->groupBy('method')->selectRaw('method, SUM(amount) AS total')->pluck('total', 'method');

        return [
            'payments' => $payments->map(fn ($v) => Money::cents($v))->all(),
            'refunds' => $refunds->map(fn ($v) => Money::cents($v))->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function summary(CashierShift $shift): array
    {
        $t = $this->totals($shift->id);
        $other = $this->otherCash($shift->id);
        $cash = ($t['payments']['cash'] ?? 0) - ($t['refunds']['cash'] ?? 0) + $other['in'] - $other['out'];

        return [
            'shift_id' => $shift->id, 'user_id' => $shift->user_id, 'status' => $shift->status,
            'opened_at' => $shift->opened_at?->toIso8601String(), 'closed_at' => $shift->closed_at?->toIso8601String(),
            'opening_cash' => Money::fmt(Money::cents($shift->opening_cash)),
            'payments_by_method' => array_map([Money::class, 'fmt'], $t['payments']),
            'refunds_by_method' => array_map([Money::class, 'fmt'], $t['refunds']),
            'other_cash_in' => Money::fmt($other['in']), 'other_cash_out' => Money::fmt($other['out']),
            'expected_cash' => Money::fmt(Money::cents($shift->opening_cash) + $cash),
            'counted_cash' => $shift->counted_cash === null ? null : Money::fmt(Money::cents($shift->counted_cash)),
            'variance' => $shift->variance === null ? null : Money::fmt(Money::cents($shift->variance)),
        ];
    }

    /**
     * Day-close sheet for a branch (or every accessible branch when none is current): collections by method, refunds, shifts,
     * invoices/discounts/waivers of the day and the outstanding balance of the day's invoices.
     *
     * @return array<string, mixed>
     */
    public function daySummary(string $date): array
    {
        $company = $this->tenant->companyId();
        $branch = $this->tenant->branchId();
        // the lab's calendar day (its own timezone), cut to UTC for the queries: a sale at 03:30 local time belongs to that local day, not to the UTC day before
        $tz = (string) (DB::table('companies')->where('id', $company)->value('timezone') ?: config('app.timezone', 'UTC'));
        $dayStart = Carbon::parse($date, $tz)->startOfDay();
        $from = $dayStart->copy()->utc();
        $to = $dayStart->copy()->endOfDay()->utc();
        // no current branch = "all branches the user may see", never "everything in the company"
        $allowed = $branch === null ? $this->tenant->accessibleBranchIds() : [$branch];
        $scope = fn ($q, string $col = 'branch_id') => $q->where('company_id', $company)->whereIn($col, $allowed);

        $payments = $scope(DB::table('payments')->forCompany())->where('status', 'posted')->whereBetween('received_at', [$from, $to])->groupBy('method')->selectRaw('method, COUNT(*) AS n, SUM(amount) AS total')->get();
        $refunds = $scope(DB::table('refunds')->forCompany())->whereBetween('refunded_at', [$from, $to])->groupBy('method')->selectRaw('method, COUNT(*) AS n, SUM(amount) AS total')->get();
        $invoices = $scope(DB::table('invoices')->forCompany())->where('status', '<>', 'void')->whereBetween('issued_at', [$from, $to])
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(subtotal),0) AS gross, COALESCE(SUM(discount_total),0) AS discounts, COALESCE(SUM(total),0) AS net, COALESCE(SUM(balance),0) AS outstanding')->first();
        $waivers = $scope(DB::table('waivers')->forCompany())->whereNull('revoked_at')->whereBetween('approved_at', [$from, $to])->selectRaw('COUNT(*) AS n, COALESCE(SUM(amount),0) AS total')->first();
        $shifts = $scope(DB::table('cashier_shifts')->forCompany())->whereBetween('opened_at', [$from, $to])->orderBy('opened_at')
            ->get(['id', 'user_id', 'status', 'opened_at', 'closed_at', 'opening_cash', 'expected_cash', 'counted_cash', 'variance']);

        $net = fn ($rows, $r) => Money::cents($rows->firstWhere('method', $r)?->total ?? 0);

        return [
            'date' => $dayStart->toDateString(), 'branch_id' => $branch,
            'collections_by_method' => $payments->mapWithKeys(fn ($r) => [$r->method => ['count' => (int) $r->n, 'total' => Money::fmt(Money::cents($r->total))]])->all(),
            'refunds_by_method' => $refunds->mapWithKeys(fn ($r) => [$r->method => ['count' => (int) $r->n, 'total' => Money::fmt(Money::cents($r->total))]])->all(),
            'net_collection' => Money::fmt($payments->sum(fn ($r) => Money::cents($r->total)) - $refunds->sum(fn ($r) => Money::cents($r->total))),
            'net_cash' => Money::fmt($net($payments, 'cash') - $net($refunds, 'cash')),
            'invoices' => ['count' => (int) $invoices->n, 'gross' => Money::fmt(Money::cents($invoices->gross)), 'discounts' => Money::fmt(Money::cents($invoices->discounts)),
                'net' => Money::fmt(Money::cents($invoices->net)), 'outstanding' => Money::fmt(Money::cents($invoices->outstanding))],
            'waivers' => ['count' => (int) $waivers->n, 'total' => Money::fmt(Money::cents($waivers->total))],
            'shifts' => $shifts->map(fn ($s) => (array) $s)->all(),
            'open_shifts' => $shifts->where('status', 'open')->count(),
        ];
    }
}
