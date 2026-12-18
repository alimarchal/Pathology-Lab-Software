<?php

namespace Tests\Support;

use App\Models\Billing\CashierShift;
use App\Models\Billing\Payment;
use App\Models\Branch;
use App\Models\User;
use App\Services\Accounting\AccountRoles;
use App\Services\Accounting\ChartSeeder;
use App\Services\Lab\PaymentService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/** A lab with a seeded chart of accounts, an Accountant and the usual counter staff. Needs BuildsLabFixtures. */
trait BuildsAccountingWorld
{
    protected function bootAccounting(string $name = 'Acc Lab'): array
    {
        $lab = $this->bootLab($name);
        app(ChartSeeder::class)->seed($lab['company']->id);
        $lab['accountant'] = $this->staff($lab, 'Accountant');
        $lab['store'] = $this->staff($lab, 'Store Keeper');

        return $lab;
    }

    /** Drop the HTTP login of the previous lab so a second lab can be built in the same test. */
    protected function forgetLogin(): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        app(CurrentTenant::class)->setBranchId(null);
    }

    protected function secondBranch(array $lab, string $code = 'LHR', string $name = 'Lahore Branch'): Branch
    {
        $branch = $this->asSystem(fn () => Branch::factory()->state(['company_id' => $lab['company']->id])->create(['code' => $code, 'name' => $name]));

        return $branch;
    }

    /** Staff limited to one branch (no branches.view_all). */
    protected function branchStaff(array $lab, string $role, Branch $branch): User
    {
        $user = $this->staff($lab, $role, $branch);
        $this->asSystem(fn () => $user->grantBranches([$branch->id]));

        return $user;
    }

    /** Order through the real HTTP stack as the receptionist; returns the JSON data. */
    protected function placeOrder(array $lab, array $body, ?User $by = null): array
    {
        return $this->as($by ?? $lab['reception'])->postJson('/lab/orders', $body + ['patient_id' => $this->patient($lab)->id, 'items' => [['type' => 'test', 'id' => $lab['hb']->id]]])->assertCreated()->json('data');
    }

    protected function role(array $lab, string $role, ?string $branchId = null, ?string $departmentId = null): string
    {
        return app(AccountRoles::class)->accountId($lab['company']->id, $role, $branchId, $departmentId);
    }

    /** Net balance (debit - credit, in whole rupees as string) of an account role, optionally for one branch. */
    protected function balance(array $lab, string $role, ?string $branchId = null, ?string $departmentId = null, bool $byBranch = false): string
    {
        $account = $this->role($lab, $role, $branchId, $departmentId);
        $q = DB::table('accounting_journal_entry_lines')->where('company_id', $lab['company']->id)->where('account_id', $account)->where('is_posted', true);
        if ($byBranch) {
            $q->where('branch_id', $branchId);
        }

        return number_format((float) $q->selectRaw('COALESCE(SUM(debit - credit), 0) AS b')->value('b'), 2, '.', '');
    }

    protected function ledgerTotals(array $lab): array
    {
        $r = DB::table('accounting_journal_entry_lines')->where('company_id', $lab['company']->id)->where('is_posted', true)->selectRaw('COALESCE(SUM(debit),0) AS d, COALESCE(SUM(credit),0) AS c')->first();

        return [number_format((float) $r->d, 2, '.', ''), number_format((float) $r->c, 2, '.', '')];
    }

    protected function grant(User $user, string ...$permissions): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($user->company_id);
        $user->givePermissionTo($permissions);
        $registrar->setPermissionsTeamId(null);
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }

    /**
     * A representative day for one lab (HQ branch): discounted split-tender order with a referrer, package paid by transfer, corporate credit
     * invoice, refunded wallet payment, advance receipt, commission payout, shift close with a cash shortage, goods receipt, consumption and
     * a supplier payment. Returns the ids the tests assert on.
     *
     * @return array<string, mixed>
     */
    protected function runScenario(array $lab): array
    {
        $cid = $lab['company']->id;
        $w = [];
        $this->openShift($lab);

        $w['referrer'] = $this->asSystem(fn () => $this->ins('referrers', ['company_id' => $cid, 'code' => 'DRX', 'name' => 'Dr X']));
        $this->asSystem(fn () => $this->ins('referrer_commission_rules', ['company_id' => $cid, 'referrer_id' => $w['referrer'], 'scope' => 'all', 'rate_type' => 'percent', 'rate' => 10, 'basis' => 'net']));
        $w['corporate'] = $this->asSystem(fn () => $this->ins('corporate_clients', ['company_id' => $cid, 'code' => 'ACME', 'name' => 'Acme Pvt Ltd', 'credit_limit' => 100000, 'payment_terms_days' => 30]));

        $this->grant($lab['reception'], 'discounts.apply', 'discounts.approve');

        // A: HB 300 + GLU 200 = 500, 4% discount (20), referrer; paid 200 cash + 280 card
        $a = $this->placeOrder($lab, ['referrer_id' => $w['referrer'], 'discount' => ['mode' => 'percent', 'value' => 4, 'reason' => 'regular'], 'items' => [['type' => 'test', 'id' => $lab['hb']->id], ['type' => 'test', 'id' => $lab['glu']->id]],
            'payments' => [['method' => 'cash', 'amount' => 200], ['method' => 'card', 'amount' => 280]]]);
        $w['invoice_a'] = $a['invoice']['id'];

        // B: package 450 paid by bank transfer
        $b = $this->placeOrder($lab, ['items' => [['type' => 'package', 'id' => $lab['pkg']->id]], 'payments' => [['method' => 'bank_transfer', 'amount' => 450]]]);
        $w['invoice_b'] = $b['invoice']['id'];

        // C: corporate credit invoice (lipid 900), unpaid
        $c = $this->placeOrder($lab, ['corporate_client_id' => $w['corporate'], 'items' => [['type' => 'test', 'id' => $lab['lip']->id]]]);
        $w['invoice_c'] = $c['invoice']['id'];

        // D: WBC 250 paid by wallet, then 100 refunded in cash (approved by the manager)
        $d = $this->placeOrder($lab, ['items' => [['type' => 'test', 'id' => $lab['wbc']->id]], 'payments' => [['method' => 'wallet', 'amount' => 250]]]);
        $w['invoice_d'] = $d['invoice']['id'];
        $payment = $this->asSystem(fn () => Payment::query()->where('invoice_id', $d['invoice']['id'])->firstOrFail());
        $this->inLab($lab, fn () => app(PaymentService::class)->refund($payment, 10000, 'cash', 'test repeated', $lab['reception'], $lab['manager']));

        // advance (on-account receipt, no invoice) of 100 cash
        $shift = $this->asSystem(fn () => CashierShift::query()->where('status', 'open')->firstOrFail());
        $patient = $this->patient($lab);
        $this->inLab($lab, fn () => Payment::query()->create([
            'receipt_no' => 'ADV-0001', 'patient_id' => $patient->id, 'shift_id' => $shift->id, 'method' => 'cash', 'amount' => 100, 'received_at' => now(), 'received_by' => $lab['reception']->id,
        ]));
        $w['advance_patient'] = $patient->id;

        // commission payout (10% of 480 net = 48), paid in cash by the manager
        $q = ['referrer_id' => $w['referrer'], 'from' => now()->subDay()->toDateString(), 'to' => now()->addDay()->toDateString(), 'method' => 'cash'];
        $this->as($lab['manager'])->postJson('/lab/commissions/payouts', $q)->assertCreated();

        // stock: PO 10 x 100 received, 2 issued to the bench, supplier paid 600 by bank
        $o = $lab['owner'];
        $sup = $this->as($o)->postJson('/admin/api/masters/suppliers', ['code' => 'SUP1', 'name' => 'Supplier One'])->assertCreated()->json('data.id');
        $item = $this->as($o)->postJson('/admin/api/masters/items', ['sku' => 'RGT1', 'name' => 'Reagent', 'category' => 'reagent', 'uom' => 'box'])->assertCreated()->json('data.id');
        $po = $this->as($o)->postJson('/admin/api/inventory/purchase-orders', ['supplier_id' => $sup, 'lines' => [['item_id' => $item, 'qty_ordered' => 10, 'unit_cost' => 100]]])->assertCreated()->json('data.id');
        $this->as($o)->postJson("/admin/api/inventory/purchase-orders/{$po}/send")->assertOk();
        $line = DB::table('purchase_order_lines')->where('purchase_order_id', $po)->value('id');
        $w['grn'] = $this->as($o)->postJson("/admin/api/inventory/purchase-orders/{$po}/receive", ['lines' => [['line_id' => $line, 'qty' => 10, 'batch_no' => 'B1', 'expiry_date' => now()->addYear()->toDateString()]]])->assertCreated()->json('data.id');
        $batch = DB::table('stock_batches')->where('item_id', $item)->value('id');
        $this->as($o)->postJson("/admin/api/inventory/batches/{$batch}/adjust", ['type' => 'issue', 'quantity' => 2])->assertOk();
        $w['supplier'] = $sup;
        $this->grant($o, 'accounting.payments_create');
        $this->as($o)->postJson('/accounting/party-payments', ['branch_id' => $lab['branch']->id, 'party_type' => 'supplier', 'entity_id' => $sup, 'direction' => 'pay', 'method' => 'bank_transfer', 'amount' => 600, 'paid_on' => now()->toDateString()])->assertCreated();

        // close the shift: expected cash = 200 + 100 (advance) - 100 (refund) - 48 (cash commission payout) = 152; count 142 -> 10 short
        $expected = (float) DB::table('payments')->where('shift_id', $shift->id)->where('method', 'cash')->where('status', 'posted')->sum('amount') - (float) DB::table('refunds')->where('shift_id', $shift->id)->where('method', 'cash')->sum('amount')
            - (float) DB::table('commission_payouts')->where('shift_id', $shift->id)->where('status', 'paid')->sum('total_amount');   // cash payouts leave the same drawer
        $this->as($lab['reception'])->postJson("/lab/shifts/{$shift->id}/close", ['counted_cash' => $expected - 10])->assertOk();
        $w['shift'] = $shift->id;

        return $w;
    }
}
