<?php

namespace Tests\Feature\Accounting;

use App\Models\Billing\CashierShift;
use App\Models\Rbac\Role;
use App\Services\Accounting\AccountRoles;
use App\Services\Lab\ShiftService;
use App\Support\Rbac\DefaultRoles;
use App\Support\Rbac\PermissionCatalog;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Money in / Money out: plain forms that post balanced double-entry through the role mapping, with limits, approval, undo and shift awareness. */
class FinanceMoneyTest extends TestCase
{
    use BuildsAccountingWorld, BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootAccounting();
        $this->grant($this->lab['reception'], 'finance.expense_create');
    }

    private function money(string $role, ?string $branch = null): string
    {
        return $this->balance($this->lab, $role, $branch ?? $this->lab['branch']->id, null, $role === 'cash');
    }

    private function body(array $over = []): array
    {
        return $over + ['kind' => 'expense', 'category' => 'electricity', 'amount' => '5000', 'method' => 'cash', 'note' => 'December bill'];
    }

    private function record($user, array $over = [])
    {
        return $this->as($user)->postJson('/finance/money/entries', $this->body($over));
    }

    private function sync(): void
    {
        [$d, $c] = $this->ledgerTotals($this->lab);
        $this->assertSame($d, $c);
    }

    public function test_expense_from_cash_posts_dr_expense_cr_cash_and_balances(): void
    {
        $this->openShift($this->lab);
        $r = $this->record($this->lab['reception'])->assertCreated()->assertJsonPath('data.status', 'posted');

        $this->assertSame('5000.00', $this->money('utilities_expense'));
        $this->assertSame('-5000.00', $this->money('cash'));
        $e = DB::table('accounting_journal_entries')->where('source_type', 'finance_entry')->where('source_id', $r->json('data.id'))->first();
        $this->assertSame('posted', $e->status);
        $this->assertSame('auto', $e->entry_kind);
        $this->assertStringStartsWith('PV-', $e->voucher_number);
        $this->sync();
    }

    public function test_every_expense_category_lands_in_its_own_account_without_picking_one(): void
    {
        $map = ['rent' => 'rent_expense', 'electricity' => 'utilities_expense', 'salaries' => 'salary_expense', 'courier' => 'courier_expense', 'repairs' => 'maintenance_expense', 'reagents' => 'reagent_expense', 'other' => 'misc_expense'];
        $this->grant($this->lab['accountant'], 'finance.expense_create');
        foreach ($map as $category => $role) {
            $this->record($this->lab['accountant'], ['category' => $category, 'amount' => '100', 'method' => 'bank'])->assertCreated();
            $this->assertSame('100.00', $this->balance($this->lab, $role), $category);
        }
        $this->assertSame('-700.00', $this->balance($this->lab, 'bank'));
        $this->sync();
    }

    public function test_other_income_wallet_and_bank_account_choice(): void
    {
        $bank2 = DB::table('accounting_bank_accounts')->where('kind', 'bank')->value('id');
        $this->record($this->lab['accountant'], ['kind' => 'income', 'category' => 'scrap', 'amount' => '750', 'method' => 'wallet'])->assertCreated();
        $this->record($this->lab['accountant'], ['kind' => 'income', 'category' => 'interest', 'amount' => '250', 'method' => 'bank', 'bank_account_id' => $bank2])->assertCreated();

        $this->assertSame('-1000.00', $this->balance($this->lab, 'other_income'));
        $this->assertSame('750.00', $this->balance($this->lab, 'wallet'));
        $this->assertSame('250.00', $this->balance($this->lab, 'bank'));
        $this->sync();
    }

    public function test_drawer_topup_withdrawal_and_bank_transfers(): void
    {
        $bank = DB::table('accounting_bank_accounts')->where('kind', 'bank')->value('id');
        $u = $this->lab['accountant'];
        $this->record($u, ['kind' => 'drawer_topup', 'amount' => '2000', 'category' => null, 'method' => 'cash'])->assertCreated();
        $this->record($u, ['kind' => 'drawer_withdrawal', 'amount' => '300', 'category' => null, 'method' => 'cash'])->assertCreated();
        $this->record($u, ['kind' => 'cash_to_bank', 'amount' => '1000', 'category' => null, 'method' => 'cash', 'bank_account_id' => $bank])->assertCreated();
        $this->record($u, ['kind' => 'bank_to_cash', 'amount' => '200', 'category' => null, 'method' => 'bank', 'bank_account_id' => $bank])->assertCreated();

        $this->assertSame('900.00', $this->money('cash'));   // 2000 - 300 - 1000 + 200
        $this->assertSame('800.00', $this->balance($this->lab, 'bank'));
        $this->assertSame('-2000.00', $this->balance($this->lab, 'capital'));
        $this->assertSame('300.00', $this->balance($this->lab, 'drawings'));
        $this->sync();
    }

    public function test_wrong_shapes_are_refused_with_a_plain_message(): void
    {
        $u = $this->lab['accountant'];
        $this->record($u, ['kind' => 'drawer_topup', 'method' => 'bank', 'category' => null])->assertStatus(422)->assertJsonPath('reason', 'finance_method');
        $this->record($u, ['kind' => 'cash_to_bank', 'method' => 'cash', 'category' => null])->assertStatus(422)->assertJsonPath('reason', 'finance_bank_required');
        $this->record($u, ['category' => 'nonsense'])->assertStatus(422)->assertJsonPath('reason', 'finance_category');
        $this->record($u, ['amount' => '0'])->assertStatus(422);
        $this->record($u, ['entry_date' => now()->addDays(2)->toDateString()])->assertStatus(422)->assertJsonPath('reason', 'finance_date');
        $card = DB::table('accounting_bank_accounts')->where('kind', 'card_clearing')->value('id');
        $this->record($u, ['method' => 'bank', 'bank_account_id' => $card])->assertStatus(422)->assertJsonPath('reason', 'finance_bank');
        $this->assertSame(0, DB::table('finance_entries')->count());
    }

    public function test_permissions_are_per_kind_and_receptionist_has_none_by_default(): void
    {
        $fresh = $this->staff($this->lab, 'Receptionist');
        $this->as($fresh)->getJson('/finance/money/options')->assertForbidden();
        $this->record($fresh)->assertForbidden();

        // expense_create only: other kinds stay closed, even with the right payload
        $r = $this->lab['reception'];
        $this->record($r, ['kind' => 'income', 'category' => 'other'])->assertForbidden()->assertJsonPath('reason', 'finance_forbidden');
        $this->record($r, ['kind' => 'drawer_topup', 'category' => null])->assertForbidden();
        $this->as($r)->postJson('/finance/money/preview', $this->body(['kind' => 'cash_to_bank']))->assertForbidden();
        $this->as($r)->getJson('/finance/money/lookup?type=supplier')->assertForbidden();
        $this->record($r)->assertCreated();
    }

    public function test_preview_describes_the_effect_and_writes_nothing(): void
    {
        $before = DB::table('accounting_journal_entries')->count();
        $res = $this->as($this->lab['reception'])->postJson('/finance/money/preview', $this->body())->assertOk();

        $lines = collect($res->json('data.lines'));
        $this->assertSame(['debit', 'credit'], $lines->pluck('side')->all());
        $this->assertSame(['increase', 'decrease'], $lines->pluck('effect')->all());
        $this->assertSame(['utilities_expense', 'cash'], $lines->pluck('role')->all());
        $this->assertSame(['5000.00', '5000.00'], $lines->pluck('amount')->all());
        $this->assertSame($before, DB::table('accounting_journal_entries')->count());
        $this->assertSame(0, DB::table('finance_entries')->count());
    }

    public function test_approval_limit_holds_big_expenses_until_someone_else_approves(): void
    {
        $this->as($this->lab['accountant'])->putJson('/finance/money/settings', ['threshold' => '1000'])->assertOk()->assertJsonPath('data.threshold', '1000.00');
        $this->as($this->lab['reception'])->putJson('/finance/money/settings', ['threshold' => '1'])->assertForbidden();

        $small = $this->record($this->lab['reception'], ['amount' => '900', 'method' => 'bank'])->assertCreated()->assertJsonPath('data.status', 'posted');
        $big = $this->record($this->lab['reception'], ['amount' => '4000', 'method' => 'bank'])->assertCreated()->assertJsonPath('data.status', 'pending');
        $id = $big->json('data.id');
        $this->assertSame('900.00', $this->balance($this->lab, 'utilities_expense'));   // nothing posted for the pending one
        $this->assertNotNull($small->json('data.id'));

        $other = $this->record($this->lab['reception'], ['amount' => '3000', 'method' => 'bank'])->assertCreated()->json('data.id');
        $this->as($this->lab['reception'])->postJson("/finance/money/entries/{$id}/approve")->assertForbidden();
        // the person who entered it can never approve it, even holding the permission
        $this->grant($this->lab['reception'], 'finance.expense_approve');
        $this->as($this->lab['reception'])->postJson("/finance/money/entries/{$id}/approve")->assertForbidden()->assertJsonPath('reason', 'finance_self_approval');

        $this->as($this->lab['accountant'])->postJson("/finance/money/entries/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'posted');
        $this->assertSame('4900.00', $this->balance($this->lab, 'utilities_expense'));
        $this->as($this->lab['accountant'])->postJson("/finance/money/entries/{$id}/approve")->assertStatus(409);

        $this->as($this->lab['accountant'])->postJson("/finance/money/entries/{$other}/reject", ['reason' => 'no bill'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame('4900.00', $this->balance($this->lab, 'utilities_expense'));
        $this->sync();
    }

    public function test_an_approver_enters_big_amounts_without_waiting(): void
    {
        $this->as($this->lab['accountant'])->putJson('/finance/money/settings', ['threshold' => '1000'])->assertOk();
        $this->record($this->lab['accountant'], ['amount' => '50000', 'method' => 'bank'])->assertCreated()->assertJsonPath('data.status', 'posted');
        // clearing the limit (blank) switches approval off again
        $this->as($this->lab['accountant'])->putJson('/finance/money/settings', ['threshold' => null])->assertOk()->assertJsonPath('data.threshold', null);
        $this->record($this->lab['reception'], ['amount' => '90000', 'method' => 'bank'])->assertCreated()->assertJsonPath('data.status', 'posted');
    }

    public function test_undo_posts_a_mirror_and_needs_a_reason(): void
    {
        $id = $this->record($this->lab['accountant'], ['method' => 'bank'])->assertCreated()->json('data.id');
        $this->as($this->lab['accountant'])->postJson("/finance/money/entries/{$id}/reverse", ['reason' => ''])->assertStatus(422);
        $this->as($this->lab['accountant'])->postJson("/finance/money/entries/{$id}/reverse", ['reason' => 'typed twice'])->assertOk()->assertJsonPath('data.status', 'reversed');

        $this->assertSame('0.00', $this->balance($this->lab, 'utilities_expense'));
        $this->assertSame('0.00', $this->balance($this->lab, 'bank'));
        $je = DB::table('accounting_journal_entries')->where('source_id', $id)->orderBy('chain_seq')->get();
        $this->assertSame(['posted', 'reversed'], $je->pluck('source_event')->all());
        $this->assertSame('reversal', $je[1]->entry_kind);
        $this->assertSame($je[1]->id, $je[0]->reversed_by_id);
        $this->as($this->lab['accountant'])->postJson("/finance/money/entries/{$id}/reverse", ['reason' => 'again'])->assertStatus(409);
        $this->sync();
    }

    public function test_maker_may_undo_own_entry_the_same_day_but_not_a_colleagues(): void
    {
        $mine = $this->record($this->lab['reception'], ['method' => 'bank'])->assertCreated()->json('data.id');
        $this->assertTrue($this->as($this->lab['reception'])->getJson('/finance/money/entries')->json('data.0.can_reverse'));
        $this->as($this->lab['reception'])->postJson("/finance/money/entries/{$mine}/reverse", ['reason' => 'typo'])->assertOk();

        $theirs = $this->record($this->lab['accountant'], ['method' => 'bank'])->assertCreated()->json('data.id');
        // without finance.view the receptionist cannot even see it
        $this->as($this->lab['reception'])->postJson("/finance/money/entries/{$theirs}/reverse", ['reason' => 'nope'])->assertNotFound();
        $this->grant($this->lab['reception'], 'finance.view');
        $this->as($this->lab['reception'])->postJson("/finance/money/entries/{$theirs}/reverse", ['reason' => 'nope'])->assertForbidden();

        // yesterday's own entry is out of reach too
        $old = $this->record($this->lab['reception'], ['method' => 'bank'])->assertCreated()->json('data.id');
        DB::table('finance_entries')->where('id', $old)->update(['created_at' => now()->subDays(2)]);
        $this->as($this->lab['reception'])->postJson("/finance/money/entries/{$old}/reverse", ['reason' => 'late'])->assertForbidden();
    }

    public function test_withdrawing_a_pending_entry_posts_nothing(): void
    {
        $this->as($this->lab['accountant'])->putJson('/finance/money/settings', ['threshold' => '10'])->assertOk();
        $id = $this->record($this->lab['reception'], ['method' => 'bank'])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->as($this->lab['reception'])->postJson("/finance/money/entries/{$id}/reverse", ['reason' => 'changed my mind'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame(0, DB::table('accounting_journal_entries')->where('source_type', 'finance_entry')->count());
    }

    public function test_closed_and_locked_periods_refuse_and_leave_no_trace(): void
    {
        $this->record($this->lab['accountant'], ['method' => 'bank'])->assertCreated();   // creates this month's period
        $period = DB::table('accounting_periods')->first();
        DB::table('accounting_periods')->where('id', $period->id)->update(['status' => 'closed', 'closed_at' => now()]);

        $entries = DB::table('finance_entries')->count();
        $this->record($this->lab['accountant'], ['method' => 'bank'])->assertStatus(409)->assertJsonPath('reason', 'period_closed');
        $this->assertSame($entries, DB::table('finance_entries')->count());

        // undoing needs an open period for the mirror too
        $id = DB::table('finance_entries')->value('id');
        $this->as($this->lab['accountant'])->postJson("/finance/money/entries/{$id}/reverse", ['reason' => 'wrong month'])->assertStatus(409)->assertJsonPath('reason', 'period_closed');
        $this->assertSame('posted', DB::table('finance_entries')->where('id', $id)->value('status'));
    }

    public function test_back_dating_is_limited_for_people_who_cannot_approve(): void
    {
        $this->record($this->lab['reception'], ['method' => 'bank', 'entry_date' => now()->subDays(60)->toDateString()])->assertStatus(422)->assertJsonPath('reason', 'finance_backdated');
        $this->record($this->lab['reception'], ['method' => 'bank', 'entry_date' => now()->subDays(3)->toDateString()])->assertCreated();
        $this->record($this->lab['accountant'], ['method' => 'bank', 'entry_date' => now()->subDays(60)->toDateString()])->assertCreated();
    }

    public function test_supplier_payment_settles_goods_receipts_and_can_be_undone(): void
    {
        $o = $this->lab['owner'];
        $sup = $this->as($o)->postJson('/admin/api/masters/suppliers', ['code' => 'SUP1', 'name' => 'Supplier One'])->assertCreated()->json('data.id');
        $item = $this->as($o)->postJson('/admin/api/masters/items', ['sku' => 'RGT1', 'name' => 'Reagent', 'category' => 'reagent', 'uom' => 'box'])->assertCreated()->json('data.id');
        $po = $this->as($o)->postJson('/admin/api/inventory/purchase-orders', ['supplier_id' => $sup, 'lines' => [['item_id' => $item, 'qty_ordered' => 10, 'unit_cost' => 100]]])->assertCreated()->json('data.id');
        $this->as($o)->postJson("/admin/api/inventory/purchase-orders/{$po}/send")->assertOk();
        $line = DB::table('purchase_order_lines')->where('purchase_order_id', $po)->value('id');
        $this->as($o)->postJson("/admin/api/inventory/purchase-orders/{$po}/receive", ['lines' => [['line_id' => $line, 'qty' => 10, 'batch_no' => 'B1', 'expiry_date' => now()->addYear()->toDateString()]]])->assertCreated();
        $grn = DB::table('goods_receipts')->value('id');
        $this->assertSame('-1000.00', $this->balance($this->lab, 'ap'));

        $id = $this->record($this->lab['accountant'], ['kind' => 'supplier_payment', 'category' => null, 'supplier_id' => $sup, 'amount' => '600', 'method' => 'bank'])->assertCreated()->json('data.id');
        $this->assertSame('-400.00', $this->balance($this->lab, 'ap'));
        $this->assertSame('-400.00', number_format((float) DB::table('accounting_journal_entry_lines')->where('ref_type', 'goods_receipt')->where('ref_id', $grn)->where('is_posted', true)->sum(DB::raw('debit - credit')), 2, '.', ''));
        $this->assertSame('-600.00', $this->balance($this->lab, 'bank'));

        $this->as($this->lab['accountant'])->postJson("/finance/money/entries/{$id}/reverse", ['reason' => 'wrong supplier'])->assertOk();
        $this->assertSame('-1000.00', $this->balance($this->lab, 'ap'));
        $this->assertSame('0.00', $this->balance($this->lab, 'bank'));
        $this->assertSame('void', DB::table('accounting_party_payments')->value('status'));
        $this->sync();
    }

    public function test_receiving_from_a_corporate_client_settles_its_open_invoices_oldest_first_and_undo_reopens_them(): void
    {
        $cid = $this->lab['company']->id;
        $client = $this->asSystem(fn () => $this->ins('corporate_clients', ['company_id' => $cid, 'code' => 'ACME', 'name' => 'Acme Pvt Ltd', 'credit_limit' => 100000, 'payment_terms_days' => 30]));
        $this->openShift($this->lab);
        $a = $this->placeOrder($this->lab, ['corporate_client_id' => $client, 'items' => [['type' => 'test', 'id' => $this->lab['lip']->id]]])['invoice']['id'];   // 900
        $b = $this->placeOrder($this->lab, ['corporate_client_id' => $client, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id]]])['invoice']['id'];      // 300
        $this->assertSame('1200.00', $this->balance($this->lab, 'ar_corporate'));

        $body = ['kind' => 'client_receipt', 'category' => null, 'corporate_client_id' => $client, 'amount' => '1000', 'method' => 'bank', 'note' => 'cheque 555'];
        $plan = $this->as($this->lab['accountant'])->postJson('/finance/money/preview', $body)->assertOk()->json('data');
        $this->assertSame(['900.00', '100.00'], array_column($plan['allocations'], 'amount'));

        $id = $this->as($this->lab['accountant'])->postJson('/finance/money/entries', $body)->assertCreated()->json('data.id');
        $this->assertSame('200.00', $this->balance($this->lab, 'ar_corporate'));
        $this->assertSame('1000.00', $this->balance($this->lab, 'bank'));
        $this->assertSame('paid', DB::table('invoices')->where('id', $a)->value('status'));
        $this->assertSame('100.00', number_format((float) DB::table('invoices')->where('id', $b)->value('amount_paid'), 2, '.', ''));
        $this->sync();

        $this->as($this->lab['accountant'])->postJson("/finance/money/entries/{$id}/reverse", ['reason' => 'bounced'])->assertOk();
        $this->assertSame('1200.00', $this->balance($this->lab, 'ar_corporate'));
        $this->assertSame('0.00', $this->balance($this->lab, 'bank'));
        $this->assertSame('issued', DB::table('invoices')->where('id', $a)->value('status'));
        $this->assertSame('0.00', number_format((float) DB::table('invoices')->where('id', $b)->value('amount_paid'), 2, '.', ''));
        $this->sync();
    }

    public function test_a_clients_surplus_stays_on_account_as_an_advance(): void
    {
        $client = $this->asSystem(fn () => $this->ins('corporate_clients', ['company_id' => $this->lab['company']->id, 'code' => 'ZED', 'name' => 'Zed Co', 'credit_limit' => 1, 'payment_terms_days' => 30]));
        $this->as($this->lab['accountant'])->postJson('/finance/money/entries', ['kind' => 'client_receipt', 'corporate_client_id' => $client, 'amount' => '700', 'method' => 'wallet'])->assertCreated();
        $this->assertSame('-700.00', $this->balance($this->lab, 'customer_advances'));
        $this->assertSame('700.00', $this->balance($this->lab, 'wallet'));
    }

    public function test_cash_taken_from_the_drawer_is_part_of_the_shifts_expected_cash_so_no_false_shortage_is_posted(): void
    {
        $this->openShift($this->lab);
        $this->placeOrder($this->lab, ['payments' => [['method' => 'cash', 'amount' => 300]]]);
        $this->record($this->lab['reception'], ['amount' => '120'])->assertCreated();               // electricity paid in cash
        $this->record($this->lab['accountant'], ['kind' => 'drawer_topup', 'category' => null, 'amount' => '50'])->assertCreated();   // goes through the open drawer too

        $shift = DB::table('cashier_shifts')->where('status', 'open')->first();
        $summary = $this->inLab($this->lab, fn () => app(ShiftService::class)->summary(CashierShift::query()->findOrFail($shift->id)), $this->lab['branch']);
        $this->assertSame('230.00', $summary['expected_cash']);   // 300 - 120 + 50
        $this->assertSame('50.00', $summary['other_cash_in']);
        $this->assertSame('120.00', $summary['other_cash_out']);

        $this->as($this->lab['reception'])->postJson("/lab/shifts/{$shift->id}/close", ['counted_cash' => 230])->assertOk();
        $this->assertSame(0, DB::table('accounting_journal_entries')->where('source_type', 'cashier_shift')->count());   // exact count: nothing over or short
        $this->assertSame('230.00', $this->money('cash'));
        $this->sync();
    }

    public function test_cash_over_and_short_post_only_the_real_difference(): void
    {
        $this->openShift($this->lab);
        $this->placeOrder($this->lab, ['payments' => [['method' => 'cash', 'amount' => 300]]]);
        $this->record($this->lab['reception'], ['amount' => '100'])->assertCreated();
        $shift = DB::table('cashier_shifts')->where('status', 'open')->value('id');
        $this->as($this->lab['reception'])->postJson("/lab/shifts/{$shift}/close", ['counted_cash' => 190])->assertOk();   // expected 200, 10 short

        $this->assertSame('10.00', $this->balance($this->lab, 'cash_over_short'));
        $this->assertSame('190.00', $this->money('cash'));   // the books now equal the count
        $this->sync();
    }

    public function test_cash_commission_payouts_and_cash_supplier_payments_are_part_of_expected_cash_too(): void
    {
        $this->openShift($this->lab);
        $cid = $this->lab['company']->id;
        $ref = $this->asSystem(fn () => $this->ins('referrers', ['company_id' => $cid, 'code' => 'DRX', 'name' => 'Dr X']));
        $this->asSystem(fn () => $this->ins('referrer_commission_rules', ['company_id' => $cid, 'referrer_id' => $ref, 'scope' => 'all', 'rate_type' => 'percent', 'rate' => 10, 'basis' => 'net']));
        $this->placeOrder($this->lab, ['referrer_id' => $ref, 'payments' => [['method' => 'cash', 'amount' => 300]]]);   // commission 30
        $this->as($this->lab['manager'])->postJson('/lab/commissions/payouts', ['referrer_id' => $ref, 'from' => now()->subDay()->toDateString(), 'to' => now()->addDay()->toDateString(), 'method' => 'cash'])->assertCreated();

        $shift = DB::table('cashier_shifts')->where('status', 'open')->value('id');
        $this->as($this->lab['reception'])->postJson("/lab/shifts/{$shift}/close", ['counted_cash' => 270])->assertOk();
        $this->assertSame(0, DB::table('accounting_journal_entries')->where('source_type', 'cashier_shift')->count());
        $this->assertSame('270.00', $this->money('cash'));
    }

    public function test_lists_are_scoped_to_company_branch_and_to_what_the_user_may_see(): void
    {
        $mine = $this->record($this->lab['accountant'], ['method' => 'bank'])->assertCreated()->json('data.id');
        $this->record($this->lab['reception'], ['method' => 'bank'])->assertCreated();

        $this->assertCount(2, $this->as($this->lab['accountant'])->getJson('/finance/money/entries')->json('data'));
        $this->assertCount(1, $this->as($this->lab['reception'])->getJson('/finance/money/entries')->json('data'));   // no finance.view: own only
        $this->as($this->lab['reception'])->getJson("/finance/money/entries/{$mine}/attachment")->assertNotFound();

        $lhr = $this->secondBranch($this->lab);
        $other = $this->branchStaff($this->lab, 'Accountant', $lhr);
        $this->assertCount(0, $this->as($other)->getJson('/finance/money/entries')->json('data'));   // another branch's books are not theirs
        $this->as($other)->postJson("/finance/money/entries/{$mine}/reverse", ['reason' => 'xyz'])->assertNotFound();
        $this->as($other)->postJson('/finance/money/entries', $this->body(['method' => 'bank', 'branch_id' => $this->lab['branch']->id]))->assertForbidden();   // not the branch he works in

        $this->forgetLogin();
        $foreign = $this->bootAccounting('Other Lab');
        $this->assertCount(0, $this->as($foreign['accountant'])->getJson('/finance/money/entries')->json('data'));
        $this->as($foreign['accountant'])->postJson("/finance/money/entries/{$mine}/reverse", ['reason' => 'xyz'])->assertNotFound();
        $this->as($foreign['accountant'])->postJson('/finance/money/entries', $this->body(['method' => 'bank', 'bank_account_id' => DB::table('accounting_bank_accounts')->where('company_id', $this->lab['company']->id)->value('id')]))->assertStatus(422);
    }

    public function test_receipt_attachment_is_stored_encrypted_and_only_visible_to_who_may_see_the_entry(): void
    {
        Storage::fake('phi');
        $id = $this->record($this->lab['reception'], ['method' => 'bank'])->assertCreated()->json('data.id');
        $file = UploadedFile::fake()->createWithContent('bill.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        $this->as($this->lab['reception'])->post("/finance/money/entries/{$id}/attachment", ['file' => $file], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.name', 'bill.png');
        $this->as($this->lab['reception'])->get("/finance/money/entries/{$id}/attachment")->assertOk();
        $this->assertSame('bill.png', $this->as($this->lab['reception'])->getJson('/finance/money/entries')->json('data.0.attachment'));

        $exe = UploadedFile::fake()->createWithContent('x.exe', 'MZ......');
        $id2 = $this->record($this->lab['reception'], ['method' => 'bank'])->assertCreated()->json('data.id');
        $this->as($this->lab['reception'])->post("/finance/money/entries/{$id2}/attachment", ['file' => $exe], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_navigation_offers_money_in_out_only_to_people_with_a_finance_permission(): void
    {
        $nav = function ($u): array {
            $this->flushSession();
            $this->app['auth']->forgetGuards();
            app(CurrentTenant::class)->setBranchId(null);

            return collect($this->actingAs($u)->get('/dashboard')->viewData('page')['props']['nav']['items'])->pluck('key')->all();
        };
        $stock = $this->staff($this->lab, 'Receptionist');
        $this->assertNotContains('money', $nav($stock));
        $this->assertContains('money', $nav($this->lab['reception']));
        $this->assertContains('money', $nav($this->lab['accountant']));
        $this->assertContains('money', $nav($this->lab['manager']));
    }

    public function test_default_roles_and_the_upgrade_of_existing_companies(): void
    {
        $perms = fn (string $role) => $this->asSystem(function () use ($role) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($this->lab['company']->id);
            $p = Role::query()->where('company_id', $this->lab['company']->id)->where('name', $role)->firstOrFail()->permissions()->pluck('name')->all();
            app(PermissionRegistrar::class)->setPermissionsTeamId(null);

            return $p;
        });
        $finance = PermissionCatalog::finance();

        $this->assertSame([], array_values(array_intersect($perms('Receptionist'), $finance)));
        $this->assertEqualsCanonicalizing($finance, array_values(array_intersect($perms('Branch Manager'), $finance)));
        $this->assertEqualsCanonicalizing($finance, array_values(array_intersect($perms('Accountant'), $finance)));
        $this->assertEqualsCanonicalizing($finance, array_values(array_intersect($perms('Owner'), $finance)));
        $this->assertSame([], array_values(array_intersect($perms('Technician'), $finance)));
    }

    public function test_upgrade_adds_finance_to_untouched_roles_and_leaves_customised_ones_alone(): void
    {
        $team = $this->lab['company']->id;
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($team);
        $bm = Role::query()->where('company_id', $team)->where('name', 'Branch Manager')->firstOrFail();
        $acc = Role::query()->where('company_id', $team)->where('name', 'Accountant')->firstOrFail();
        // simulate a company provisioned before this release: no finance permissions; the accountant role was customised (lost a stock permission)
        $bm->revokePermissionTo(PermissionCatalog::finance());
        $acc->revokePermissionTo(PermissionCatalog::finance());
        $acc->revokePermissionTo('coupons.manage');
        $registrar->setPermissionsTeamId(null);

        $report = DefaultRoles::upgradeExisting($team);
        $registrar->setPermissionsTeamId($team);
        $this->assertEqualsCanonicalizing(PermissionCatalog::finance(), array_values(array_intersect($bm->fresh()->permissions()->pluck('name')->all(), PermissionCatalog::finance())));
        $this->assertSame([], array_values(array_intersect($acc->fresh()->permissions()->pluck('name')->all(), PermissionCatalog::finance())));
        $registrar->setPermissionsTeamId(null);
        $this->assertContains('Accountant', array_column($report['customised'], 'role'));
        $this->assertContains('Branch Manager', array_column($report['upgraded'], 'role'));
    }

    public function test_a_company_without_a_chart_is_told_plainly(): void
    {
        $this->forgetLogin();
        $plain = $this->bootLab('Plain Lab 2');
        $this->grant($plain['reception'], 'finance.expense_create');
        $this->as($plain['reception'])->postJson('/finance/money/entries', $this->body(['method' => 'bank']))->assertStatus(409)->assertJsonPath('reason', 'accounting_off');
        $this->as($plain['reception'])->getJson('/finance/money/options')->assertOk()->assertJsonPath('data.enabled', false);
    }

    public function test_every_entry_is_audited(): void
    {
        $id = $this->record($this->lab['accountant'], ['method' => 'bank'])->assertCreated()->json('data.id');
        $this->as($this->lab['accountant'])->postJson("/finance/money/entries/{$id}/reverse", ['reason' => 'audit me'])->assertOk();
        $actions = DB::table('audit_logs')->where('auditable_id', $id)->get()->map(fn ($r) => json_decode((string) $r->new_values, true)['action'] ?? $r->event)->all();
        $this->assertContains('recorded', $actions);
        $this->assertContains('reversed', $actions);
    }

    public function test_courier_role_is_provisioned_for_companies_seeded_before_it_existed(): void
    {
        DB::table('accounting_account_roles')->where('company_id', $this->lab['company']->id)->where('role', 'courier_expense')->delete();
        app(AccountRoles::class)->forget();

        $this->record($this->lab['accountant'], ['category' => 'courier', 'method' => 'bank'])->assertCreated();
        $this->assertSame('5000.00', $this->balance($this->lab, 'courier_expense'));
    }
}
