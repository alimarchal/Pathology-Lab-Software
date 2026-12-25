<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingException;
use App\Models\Accounting\FinanceEntry;
use App\Models\Accounting\JournalEntry;
use App\Models\Accounting\PartyPayment;
use App\Models\Billing\Invoice;
use App\Models\Billing\Payment;
use App\Models\Platform\Setting;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Lab\InvoiceService;
use App\Services\Lab\PaymentService;
use App\Services\Lab\ShiftService;
use App\Services\NumberSequenceService;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "Money in / Money out": the simple front of the books. A receptionist (or any non-accountant with the permission) says WHAT happened in plain
 * words (an expense, other income, a supplier paid, a corporate client paid us, cash added to or taken from the drawer, cash banked); this class
 * turns it into balanced double-entry through the roles -> accounts mapping (nobody picks an account), in one transaction, and can undo it with a
 * reason. Supplier payments and client receipts go through the normal party-payment / invoice-payment machinery so ageing and invoice balances stay true.
 *
 * Approval: an optional company limit (setting finance.approval_threshold): money going out above it, entered by someone without
 * finance.expense_approve, waits as `pending` and posts only when an approver accepts it (never the person who entered it).
 */
class FinanceService
{
    /** kind => permission needed, voucher type, whether the approval limit applies */
    public const KINDS = [
        'expense' => ['perm' => 'finance.expense_create', 'voucher' => 'PV', 'limited' => true],
        'income' => ['perm' => 'finance.income_create', 'voucher' => 'RV', 'limited' => false],
        'supplier_payment' => ['perm' => 'finance.supplier_pay', 'voucher' => 'PV', 'limited' => true],
        'client_receipt' => ['perm' => 'finance.client_receive', 'voucher' => 'RV', 'limited' => false],
        'drawer_topup' => ['perm' => 'finance.cash_transfer', 'voucher' => 'JV', 'limited' => false],
        'drawer_withdrawal' => ['perm' => 'finance.cash_transfer', 'voucher' => 'JV', 'limited' => false],
        'cash_to_bank' => ['perm' => 'finance.cash_transfer', 'voucher' => 'JV', 'limited' => false],
        'bank_to_cash' => ['perm' => 'finance.cash_transfer', 'voucher' => 'JV', 'limited' => false],
    ];

    /** expense category => account role */
    public const EXPENSE_CATEGORIES = [
        'rent' => 'rent_expense', 'electricity' => 'utilities_expense', 'salaries' => 'salary_expense', 'courier' => 'courier_expense',
        'repairs' => 'maintenance_expense', 'reagents' => 'reagent_expense', 'other' => 'misc_expense',
    ];

    /** other-income category => account role (all land in miscellaneous income; the category stays on the record for reporting) */
    public const INCOME_CATEGORIES = ['interest' => 'other_income', 'rent_received' => 'other_income', 'scrap' => 'other_income', 'other' => 'other_income'];

    /** People without finance.expense_approve may not back-date further than this many days. */
    public const BACKDATE_DAYS = 31;

    private const PARTY_METHOD = ['cash' => 'cash', 'bank' => 'bank_transfer', 'wallet' => 'wallet'];

    public function __construct(
        private readonly JournalService $journal,
        private readonly AccountRoles $roles,
        private readonly PartyPaymentService $partyPayments,
        private readonly PaymentService $payments,
        private readonly InvoiceService $invoices,
        private readonly ShiftService $shifts,
        private readonly PeriodService $periods,
        private readonly NumberSequenceService $numbers,
        private readonly AuditLogger $audit,
        private readonly CurrentTenant $tenant,
    ) {}

    /** The optional limit above which money out needs an approver; null = no limit. */
    public function threshold(): ?string
    {
        $v = Setting::lookup('finance.approval_threshold');
        $amount = is_array($v) ? ($v['amount'] ?? null) : null;

        return $amount !== null && Money::cents((string) $amount) > 0 ? Money::fmt(Money::cents((string) $amount)) : null;
    }

    public function setThreshold(?string $amount): ?string
    {
        $clean = $amount === null || $amount === '' || Money::cents($amount) <= 0 ? null : Money::fmt(Money::cents($amount));
        // company-wide: written outside any branch context, otherwise the row would silently become a branch override
        $this->tenant->runAs((string) $this->tenant->companyId(), null, fn () => Setting::put('finance', 'finance.approval_threshold', ['amount' => $clean]));

        return $clean;
    }

    /**
     * What the entry would do, without writing anything: plain-language lines (account, side, effect) plus whether it needs an approver.
     *
     * @param  array<string, mixed>  $d  validated FinanceEntryRequest data
     * @return array{lines: list<array<string, mixed>>, allocations: list<array<string, mixed>>, needs_approval: bool, threshold: ?string, entry_date: string}
     */
    public function plan(array $d, User $by, bool $enforce = true): array
    {
        $companyId = (string) $by->company_id;
        $kind = (string) $d['kind'];
        $cfg = self::KINDS[$kind] ?? throw new AccountingException('Unknown kind of entry.', 'finance_kind', 422);

        if ($enforce && ! $by->can($cfg['perm'])) {
            throw new AccountingException('You are not allowed to record this.', 'finance_forbidden', 403);
        }
        if (! $this->roles->active($companyId)) {
            throw new AccountingException('Accounting is not switched on for this company yet. Ask the administrator to set up the chart of accounts.', 'accounting_off', 409);
        }

        $branchId = (string) $d['branch_id'];
        if (! in_array($branchId, $this->tenant->accessibleBranchIds($by), true)) {
            throw new AccountingException('You do not have access to this branch.', 'finance_branch', 403);
        }

        $cents = Money::cents((string) $d['amount']);
        if ($cents <= 0) {
            throw new AccountingException('The amount must be greater than zero.', 'finance_amount', 422);
        }

        $method = (string) $d['method'];
        $bankId = $d['bank_account_id'] ?? null;
        $this->assertShape($companyId, $kind, $method, $bankId, $d);

        $today = $this->periods->today($companyId);
        $date = $kind === 'client_receipt' ? $today : (string) ($d['entry_date'] ?? $today);
        if ($date > $today) {
            throw new AccountingException('The date cannot be in the future.', 'finance_date', 422);
        }
        if ($date < Carbon::parse($today)->subDays(self::BACKDATE_DAYS)->toDateString() && $enforce && ! $by->can('finance.expense_approve')) {
            throw new AccountingException('This date is too far back. Ask a manager or the accountant.', 'finance_backdated', 422);
        }

        // say so up front (the preview shows this) instead of only when Record is pressed; posting re-checks it
        $period = DB::table('accounting_periods')->where('company_id', $companyId)->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->first();
        if ($period !== null && $period->status !== 'open') {
            throw new AccountingException("The accounting period {$period->name} is {$period->status}: nothing can be posted in it.", 'period_closed', 409, ['period' => $period->name]);
        }

        $allocations = [];
        $lines = [];
        $money = fn () => $this->moneyAccount($companyId, $method, $branchId, $bankId);
        $cash = fn () => $this->roles->accountId($companyId, 'cash', $branchId);

        switch ($kind) {
            case 'expense':
                $lines = [['account_id' => $this->roles->accountId($companyId, self::EXPENSE_CATEGORIES[(string) $d['category']]), 'side' => 'debit'], ['account_id' => $money(), 'side' => 'credit']];
                break;
            case 'income':
                $lines = [['account_id' => $money(), 'side' => 'debit'], ['account_id' => $this->roles->accountId($companyId, 'other_income'), 'side' => 'credit']];
                break;
            case 'drawer_topup':
                $lines = [['account_id' => $cash(), 'side' => 'debit'], ['account_id' => $this->roles->accountId($companyId, 'capital'), 'side' => 'credit']];
                break;
            case 'drawer_withdrawal':
                $lines = [['account_id' => $this->roles->accountId($companyId, 'drawings'), 'side' => 'debit'], ['account_id' => $cash(), 'side' => 'credit']];
                break;
            case 'cash_to_bank':
                $lines = [['account_id' => $this->moneyAccount($companyId, 'bank', $branchId, $bankId), 'side' => 'debit'], ['account_id' => $cash(), 'side' => 'credit']];
                break;
            case 'bank_to_cash':
                $lines = [['account_id' => $cash(), 'side' => 'debit'], ['account_id' => $this->moneyAccount($companyId, 'bank', $branchId, $bankId), 'side' => 'credit']];
                break;
            case 'supplier_payment':
                $lines = [['account_id' => $this->roles->accountId($companyId, 'ap'), 'side' => 'debit'], ['account_id' => $money(), 'side' => 'credit']];
                break;
            case 'client_receipt':
                $allocations = $this->allocate($companyId, $branchId, (string) $d['corporate_client_id'], $cents);
                $applied = array_sum(array_column($allocations, 'cents'));
                $lines = [['account_id' => $money(), 'side' => 'debit', 'cents' => $cents]];
                if ($applied > 0) {
                    $lines[] = ['account_id' => $this->roles->accountId($companyId, 'ar_corporate'), 'side' => 'credit', 'cents' => $applied];
                }
                if ($cents - $applied > 0) {
                    $lines[] = ['account_id' => $this->roles->accountId($companyId, 'customer_advances'), 'side' => 'credit', 'cents' => $cents - $applied];
                }
                break;
        }

        $names = DB::table('accounting_chart_of_accounts')->where('company_id', $companyId)->whereIn('id', array_column($lines, 'account_id'))->get(['id', 'code', 'name', 'name_ur', 'normal_balance'])->keyBy('id');
        $roleOf = DB::table('accounting_account_roles')->where('company_id', $companyId)->whereIn('account_id', array_column($lines, 'account_id'))->pluck('role', 'account_id');

        $out = [];
        foreach ($lines as $l) {
            $a = $names[$l['account_id']];
            $c = $l['cents'] ?? $cents;
            $out[] = [
                'account_id' => $l['account_id'], 'code' => $a->code, 'account' => $a->name, 'account_ur' => $a->name_ur, 'role' => $roleOf[$l['account_id']] ?? null,
                'side' => $l['side'], 'amount' => Money::fmt($c), 'effect' => $l['side'] === $a->normal_balance ? 'increase' : 'decrease',
            ];
        }

        $limit = $this->threshold();
        $needsApproval = $cfg['limited'] && $limit !== null && ! $by->can('finance.expense_approve') && $cents > Money::cents($limit);

        return ['lines' => $out, 'allocations' => array_map(fn ($a) => ['invoice_id' => $a['invoice_id'], 'invoice_no' => $a['invoice_no'], 'amount' => Money::fmt($a['cents'])], $allocations), 'needs_approval' => $needsApproval, 'threshold' => $limit, 'entry_date' => $date];
    }

    /**
     * @param  array<string, mixed>  $d  validated request data
     */
    public function create(array $d, User $by): FinanceEntry
    {
        $companyId = (string) $by->company_id;
        $branchId = (string) $d['branch_id'];

        return $this->tenant->runAs($companyId, $branchId, fn () => DB::transaction(function () use ($d, $by, $companyId, $branchId) {
            app(LedgerChainService::class)->queue();
            $plan = $this->plan($d, $by);
            $kind = (string) $d['kind'];

            $entry = new FinanceEntry([
                'branch_id' => $branchId, 'entry_no' => $this->numbers->next('finance_entry', $branchId, null, $companyId), 'kind' => $kind, 'category' => $d['category'] ?? null,
                'amount' => Money::fmt(Money::cents((string) $d['amount'])), 'entry_date' => $plan['entry_date'], 'method' => $d['method'], 'bank_account_id' => $d['bank_account_id'] ?? null,
                'supplier_id' => $d['supplier_id'] ?? null, 'corporate_client_id' => $d['corporate_client_id'] ?? null,
                'reference' => $d['reference'] ?? null, 'note' => $d['note'] ?? null, 'status' => $plan['needs_approval'] ? 'pending' : 'posted',
            ]);
            $entry->forceFill(['created_by' => $by->getKey()])->save();

            if (! $plan['needs_approval']) {
                $this->post($entry, $by);
            }

            $this->audit->custom($companyId, $branchId, 'custom', 'finance_entry', $entry->id, null, ['action' => $plan['needs_approval'] ? 'submitted' : 'recorded', 'kind' => $kind, 'amount' => $entry->amount, 'no' => $entry->entry_no]);

            return $entry->refresh();
        }));
    }

    public function approve(FinanceEntry $entry, User $by): FinanceEntry
    {
        return $this->tenant->runAs((string) $entry->company_id, $entry->branch_id, fn () => DB::transaction(function () use ($entry, $by) {
            app(LedgerChainService::class)->queue();
            $entry = FinanceEntry::query()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
            $this->assertApprover($entry, $by);

            $entry->forceFill(['approved_by' => $by->getKey(), 'approved_at' => now()]);
            $this->post($entry, $by);
            $entry->forceFill(['status' => 'posted'])->save();
            $this->audit->custom((string) $entry->company_id, $entry->branch_id, 'custom', 'finance_entry', $entry->id, null, ['action' => 'approved', 'no' => $entry->entry_no]);

            return $entry->refresh();
        }));
    }

    public function reject(FinanceEntry $entry, string $reason, User $by): FinanceEntry
    {
        return $this->tenant->runAs((string) $entry->company_id, $entry->branch_id, fn () => DB::transaction(function () use ($entry, $reason, $by) {
            $entry = FinanceEntry::query()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
            $this->assertApprover($entry, $by);

            $entry->forceFill(['status' => 'rejected', 'approved_by' => $by->getKey(), 'approved_at' => now(), 'decision_note' => mb_substr($reason, 0, 255)])->save();
            $this->audit->custom((string) $entry->company_id, $entry->branch_id, 'custom', 'finance_entry', $entry->id, null, ['action' => 'rejected', 'no' => $entry->entry_no, 'reason' => $reason]);

            return $entry->refresh();
        }));
    }

    /** Can this user undo this entry? Anyone with finance.reverse; the person who entered it may undo it on the same day. */
    public function canReverse(FinanceEntry $entry, User $by): bool
    {
        if (! in_array($entry->status, ['posted', 'pending'], true)) {
            return false;
        }

        return $by->can('finance.reverse')
            || ($entry->created_by === $by->getKey() && $entry->created_at->setTimezone($this->zone((string) $entry->company_id))->toDateString() === $this->periods->today((string) $entry->company_id));
    }

    public function reverse(FinanceEntry $entry, string $reason, User $by): FinanceEntry
    {
        return $this->tenant->runAs((string) $entry->company_id, $entry->branch_id, fn () => DB::transaction(function () use ($entry, $reason, $by) {
            app(LedgerChainService::class)->queue();
            $entry = FinanceEntry::query()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
            if (! in_array($entry->status, ['posted', 'pending'], true)) {
                throw new AccountingException($entry->status === 'reversed' ? 'This was already undone.' : 'This cannot be undone.', 'finance_not_reversible', 409);
            }
            if (! $this->canReverse($entry, $by)) {
                throw new AccountingException('You may only undo your own entries on the day you made them. Ask a manager or the accountant.', 'finance_forbidden', 403);
            }
            if (! in_array((string) $entry->branch_id, $this->tenant->accessibleBranchIds($by), true)) {
                throw new AccountingException('You do not have access to this branch.', 'finance_branch', 403);
            }

            $reason = mb_substr(trim($reason), 0, 255);

            if ($entry->status === 'pending') {
                $entry->forceFill(['status' => 'rejected', 'decision_note' => 'Withdrawn: '.$reason])->save();
                $this->audit->custom((string) $entry->company_id, $entry->branch_id, 'custom', 'finance_entry', $entry->id, null, ['action' => 'withdrawn', 'no' => $entry->entry_no, 'reason' => $reason]);

                return $entry->refresh();
            }

            $companyId = (string) $entry->company_id;
            if ($entry->journal_entry_id !== null) {
                $entry->reversal_entry_id = $this->mirror($entry, $reason, $by);
            }
            if ($entry->kind === 'client_receipt') {
                $this->voidReceipts($entry, $reason, $by);
            }
            if ($entry->party_payment_id !== null) {
                $this->partyPayments->void(PartyPayment::query()->findOrFail($entry->party_payment_id), 'Undone: '.$reason, $by);
            }

            $entry->forceFill(['status' => 'reversed', 'reversed_by' => $by->getKey(), 'reversed_at' => now(), 'reverse_reason' => $reason])->save();
            $this->audit->custom($companyId, $entry->branch_id, 'custom', 'finance_entry', $entry->id, null, ['action' => 'reversed', 'no' => $entry->entry_no, 'reason' => $reason]);

            return $entry->refresh();
        }));
    }

    // ------------------------------------------------------------------------------------------------------------ posting

    private function post(FinanceEntry $entry, User $by): void
    {
        $d = [
            'kind' => $entry->kind, 'branch_id' => $entry->branch_id, 'amount' => $entry->amount, 'method' => $entry->method, 'bank_account_id' => $entry->bank_account_id,
            'category' => $entry->category, 'supplier_id' => $entry->supplier_id, 'corporate_client_id' => $entry->corporate_client_id, 'entry_date' => $entry->entry_date->toDateString(),
        ];
        // an approver posts what the maker asked for; the maker's own permission and date limit were checked when it was entered
        $plan = $this->plan($d, $by, enforce: false);

        // cash that crosses a drawer belongs to the open shift of that drawer, so the shift's expected cash matches the books
        if ($this->touchesCash($entry->kind, $entry->method) && in_array($entry->kind, ['expense', 'income', 'drawer_topup', 'drawer_withdrawal', 'cash_to_bank', 'bank_to_cash'], true)) {
            $entry->shift_id = $this->shifts->drawerShiftId($by, (string) $entry->branch_id);
        }

        if ($entry->kind === 'supplier_payment') {
            $payment = $this->partyPayments->create([
                'branch_id' => $entry->branch_id, 'party_type' => 'supplier', 'entity_id' => $entry->supplier_id, 'direction' => 'pay', 'method' => self::PARTY_METHOD[$entry->method],
                'bank_account_id' => $entry->bank_account_id, 'amount' => $entry->amount, 'paid_on' => $entry->entry_date->toDateString(), 'reference' => $entry->reference, 'notes' => $entry->note,
            ], $by);
            $entry->party_payment_id = $payment->id;
            $entry->save();

            return;
        }

        if ($entry->kind === 'client_receipt') {
            $this->receiveFromClient($entry, $plan, $by);

            return;
        }

        $lines = array_map(fn (array $l) => ['account_id' => $l['account_id'], 'debit' => $l['side'] === 'debit' ? $l['amount'] : 0, 'credit' => $l['side'] === 'credit' ? $l['amount'] : 0], $plan['lines']);
        $je = $this->journal->record([
            'branch_id' => $entry->branch_id, 'entry_date' => $entry->entry_date->toDateString(), 'voucher_type' => self::KINDS[$entry->kind]['voucher'], 'entry_kind' => 'auto',
            'reference' => $entry->entry_no, 'description' => $this->describe($entry), 'source_type' => 'finance_entry', 'source_id' => $entry->id, 'source_event' => 'posted',
        ], $lines, $by);
        $entry->journal_entry_id = $je->id;
        $entry->save();
    }

    /** @param  array<string, mixed>  $plan */
    private function receiveFromClient(FinanceEntry $entry, array $plan, User $by): void
    {
        $method = self::PARTY_METHOD[$entry->method];
        $applied = 0;

        foreach ($plan['allocations'] as $a) {
            $invoice = Invoice::query()->whereKey($a['invoice_id'])->firstOrFail();
            $payment = $this->payments->record($invoice, $method, Money::cents($a['amount']), $by, $entry->reference ?? $entry->entry_no);
            DB::table('finance_entry_payments')->insert(['company_id' => $entry->company_id, 'finance_entry_id' => $entry->id, 'payment_id' => $payment->id]);
            $applied += Money::cents($a['amount']);
        }

        $rest = Money::cents($entry->amount) - $applied;
        if ($rest > 0) {
            $payment = $this->partyPayments->create([
                'branch_id' => $entry->branch_id, 'party_type' => 'corporate', 'entity_id' => $entry->corporate_client_id, 'direction' => 'receive', 'method' => $method,
                'bank_account_id' => null, 'amount' => Money::fmt($rest), 'paid_on' => $entry->entry_date->toDateString(), 'reference' => $entry->reference ?? $entry->entry_no, 'notes' => $entry->note,
            ], $by);
            $entry->party_payment_id = $payment->id;
        }
        $entry->save();
    }

    private function voidReceipts(FinanceEntry $entry, string $reason, User $by): void
    {
        foreach (DB::table('finance_entry_payments')->where('company_id', $entry->company_id)->where('finance_entry_id', $entry->id)->pluck('payment_id') as $paymentId) {
            $payment = Payment::query()->whereKey($paymentId)->lockForUpdate()->firstOrFail();
            if ($payment->status === 'void') {
                continue;
            }
            if (DB::table('refunds')->where('company_id', $payment->company_id)->where('payment_id', $payment->id)->exists()) {
                throw new AccountingException('A receipt of this entry was already refunded from billing, so it cannot be undone here.', 'finance_has_refund', 409);
            }

            $payment->forceFill(['status' => 'void', 'voided_at' => now(), 'voided_by' => $by->getKey(), 'void_reason' => mb_substr('Undone: '.$reason, 0, 255)])->save();
            if ($payment->invoice_id !== null) {
                $this->invoices->refreshPaid(Invoice::query()->whereKey($payment->invoice_id)->lockForUpdate()->firstOrFail());
            }
        }
    }

    /** Mirror entry of a posted journal entry; the original is marked reversed (the same bookkeeping JournalService::reverse does for manual entries). */
    private function mirror(FinanceEntry $entry, string $reason, User $by): string
    {
        $original = JournalEntry::query()->whereKey($entry->journal_entry_id)->lockForUpdate()->firstOrFail();
        $lines = DB::table('accounting_journal_entry_lines')->where('company_id', $original->company_id)->where('journal_entry_id', $original->id)->orderBy('line_no')->get();
        $mirror = $lines->map(fn ($l) => [
            'account_id' => $l->account_id, 'debit' => $l->credit, 'credit' => $l->debit, 'branch_id' => $l->branch_id, 'department_id' => $l->department_id,
            'party_id' => $l->party_id, 'ref_type' => $l->ref_type, 'ref_id' => $l->ref_id, 'description' => $l->description,
        ])->all();

        $reversal = $this->journal->record([
            'branch_id' => $original->branch_id, 'entry_date' => $this->periods->today((string) $original->company_id), 'voucher_type' => self::KINDS[$entry->kind]['voucher'], 'entry_kind' => 'reversal',
            'reference' => $entry->entry_no, 'description' => mb_substr("Undo of {$entry->entry_no}: {$reason}", 0, 500), 'reversal_of_id' => $original->id,
            'source_type' => 'finance_entry', 'source_id' => $entry->id, 'source_event' => 'reversed',
        ], $mirror, $by);

        $original->forceFill(['reversed_by_id' => $reversal->id, 'reversed_at' => now()])->save();

        return $reversal->id;
    }

    // ------------------------------------------------------------------------------------------------------------ rules

    private function assertApprover(FinanceEntry $entry, User $by): void
    {
        if ($entry->status !== 'pending') {
            throw new AccountingException('This is not waiting for approval.', 'finance_not_pending', 409);
        }
        if (! $by->can('finance.expense_approve')) {
            throw new AccountingException('You are not allowed to approve.', 'finance_forbidden', 403);
        }
        if ($entry->created_by === $by->getKey()) {
            throw new AccountingException('Someone else must approve what you entered.', 'finance_self_approval', 403);
        }
        if (! in_array((string) $entry->branch_id, $this->tenant->accessibleBranchIds($by), true)) {
            throw new AccountingException('You do not have access to this branch.', 'finance_branch', 403);
        }
    }

    /** @param  array<string, mixed>  $d */
    private function assertShape(string $companyId, string $kind, string $method, ?string $bankId, array $d): void
    {
        $fail = fn (string $msg, string $reason) => throw new AccountingException($msg, $reason, 422);

        if (in_array($kind, ['drawer_topup', 'drawer_withdrawal', 'cash_to_bank'], true) && $method !== 'cash') {
            $fail('This is about the cash drawer.', 'finance_method');
        }
        if ($kind === 'bank_to_cash' && $method !== 'bank') {
            $fail('Money comes from the bank.', 'finance_method');
        }
        if (in_array($kind, ['cash_to_bank', 'bank_to_cash'], true) && $bankId === null) {
            $fail('Choose the bank account.', 'finance_bank_required');
        }
        if ($kind === 'expense' && ! isset(self::EXPENSE_CATEGORIES[(string) ($d['category'] ?? '')])) {
            $fail('Choose what the expense was for.', 'finance_category');
        }
        if ($kind === 'income' && ! isset(self::INCOME_CATEGORIES[(string) ($d['category'] ?? '')])) {
            $fail('Choose what the income was for.', 'finance_category');
        }
        if ($kind === 'supplier_payment' && empty($d['supplier_id'])) {
            $fail('Choose the supplier.', 'finance_supplier');
        }
        if ($kind === 'client_receipt' && empty($d['corporate_client_id'])) {
            $fail('Choose the corporate client.', 'finance_client');
        }
        if ($method !== 'bank' && $bankId !== null && ! in_array($kind, ['cash_to_bank'], true)) {
            $fail('A bank account only applies to bank money.', 'finance_bank_method');
        }
        if ($bankId !== null) {
            $kindOf = DB::table('accounting_bank_accounts')->where('company_id', $companyId)->where('id', $bankId)->where('is_active', true)->value('kind');
            if ($kindOf !== 'bank') {
                $fail('Choose one of the bank accounts.', 'finance_bank');
            }
        }
        if ($kind === 'supplier_payment' && ! DB::table('suppliers')->where('company_id', $companyId)->where('id', $d['supplier_id'])->exists()) {
            $fail('Unknown supplier.', 'finance_supplier');
        }
        if ($kind === 'client_receipt' && ! DB::table('corporate_clients')->where('company_id', $companyId)->where('id', $d['corporate_client_id'])->exists()) {
            $fail('Unknown corporate client.', 'finance_client');
        }
    }

    private function touchesCash(string $kind, string $method): bool
    {
        return $method === 'cash' || $kind === 'bank_to_cash';
    }

    private function moneyAccount(string $companyId, string $method, string $branchId, ?string $bankAccountId): string
    {
        if ($bankAccountId !== null && $method === 'bank') {
            return (string) DB::table('accounting_bank_accounts')->where('company_id', $companyId)->where('id', $bankAccountId)->value('account_id');
        }

        return match ($method) {
            'cash' => $this->roles->accountId($companyId, 'cash', $branchId),
            'wallet' => $this->roles->accountId($companyId, 'wallet'),
            default => $this->roles->accountId($companyId, 'bank'),
        };
    }

    /**
     * Open invoices of the client at this branch, oldest first, filled with the amount.
     *
     * @return list<array{invoice_id: string, invoice_no: string, cents: int}>
     */
    private function allocate(string $companyId, string $branchId, string $clientId, int $cents): array
    {
        $left = $cents;
        $out = [];
        $rows = DB::table('invoices')->where('company_id', $companyId)->where('branch_id', $branchId)->where('corporate_client_id', $clientId)->whereIn('status', ['issued', 'partially_paid'])
            ->where('balance', '>', 0)->orderBy('issued_at')->orderBy('invoice_no')->get(['id', 'invoice_no', 'balance']);

        foreach ($rows as $inv) {
            if ($left <= 0) {
                break;
            }
            $take = min($left, Money::cents($inv->balance));
            $out[] = ['invoice_id' => $inv->id, 'invoice_no' => $inv->invoice_no, 'cents' => $take];
            $left -= $take;
        }

        return $out;
    }

    private function describe(FinanceEntry $e): string
    {
        $label = match ($e->kind) {
            'expense' => 'Expense: '.($e->category ?? ''), 'income' => 'Other income: '.($e->category ?? ''), 'drawer_topup' => 'Cash added to the drawer',
            'drawer_withdrawal' => 'Cash taken out of the drawer', 'cash_to_bank' => 'Cash deposited to the bank', 'bank_to_cash' => 'Cash withdrawn from the bank', default => $e->kind,
        };

        return mb_substr($label.($e->note ? ' - '.$e->note : ''), 0, 500);
    }

    private function zone(string $companyId): string
    {
        return (string) (DB::table('companies')->where('id', $companyId)->value('timezone') ?: config('app.timezone'));
    }
}
