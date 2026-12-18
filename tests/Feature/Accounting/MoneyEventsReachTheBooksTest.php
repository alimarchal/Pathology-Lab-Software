<?php

namespace Tests\Feature\Accounting;

use App\Models\Billing\Coupon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/**
 * Owner's rule: nobody types a journal entry for a normal money event. Invoices, receipts, discounts, coupons, waivers, refunds, advances, shift
 * and day close (cash over / short), referrer commission, stock purchases and supplier payments all reach the books by themselves, balanced,
 * exactly once. This test drives them through the real HTTP stack, then proves NO money row in the system lacks its ledger entry.
 */
class MoneyEventsReachTheBooksTest extends TestCase
{
    use BuildsAccountingWorld, BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootAccounting();
        $this->grant($this->lab['reception'], 'discounts.apply');
    }

    private function sum(string $role, ?string $refType = null, ?string $refId = null): string
    {
        return number_format((float) DB::table('accounting_journal_entry_lines')->where('company_id', $this->lab['company']->id)->where('is_posted', true)->where('account_id', $this->role($this->lab, $role))
            ->when($refType, fn ($q) => $q->where('ref_type', $refType))->when($refId, fn ($q) => $q->where('ref_id', $refId))->sum(DB::raw('debit - credit')), 2, '.', '');
    }

    private function arOf(string $invoiceId): string
    {
        return number_format((float) DB::table('accounting_journal_entry_lines')->where('ref_type', 'invoice')->where('ref_id', $invoiceId)->where('is_posted', true)->sum(DB::raw('debit - credit')), 2, '.', '');
    }

    public function test_coupon_discount_reaches_discount_allowed_and_receivable_matches_the_invoice(): void
    {
        $this->openShift($this->lab);
        $this->asSystem(fn () => Coupon::factory()->state(['company_id' => $this->lab['company']->id])->create(['kind' => 'percent', 'value' => 10, 'code' => 'SAVE10']));
        $o = $this->placeOrder($this->lab, ['coupon_code' => 'SAVE10', 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['glu']->id]]]);
        $inv = $o['invoice']['id'];

        $this->assertSame('50.00', $this->sum('discount_allowed'));
        $this->assertSame('450.00', $this->arOf($inv));
    }

    public function test_waiver_and_a_discount_approved_later_adjust_the_books_not_edit_them(): void
    {
        $this->openShift($this->lab);
        $inv = $this->placeOrder($this->lab, ['items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['glu']->id]]])['invoice']['id'];
        $this->assertSame('500.00', $this->arOf($inv));

        $req = $this->as($this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'waiver', 'subject_id' => $inv, 'reason' => 'charity case', 'payload' => ['category' => 'charity', 'amount' => 100]])->assertCreated()->json('data');
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$req['id']}/approve")->assertOk();

        $this->assertSame('400.00', $this->arOf($inv));
        $this->assertSame('100.00', $this->sum('discount_allowed'));
        $kinds = DB::table('accounting_journal_entries')->where('source_type', 'invoice')->where('source_id', $inv)->orderBy('chain_seq')->pluck('entry_kind')->all();
        $this->assertSame(['auto', 'adjustment'], $kinds);   // the original entry is untouched
    }

    public function test_part_payments_card_refund_and_overage_close_all_reach_the_books(): void
    {
        $this->openShift($this->lab);
        $inv = $this->placeOrder($this->lab, ['items' => [['type' => 'test', 'id' => $this->lab['lip']->id]], 'payments' => [['method' => 'card', 'amount' => 400]]])['invoice']['id'];   // 900 invoice
        $this->assertSame('500.00', $this->arOf($inv));

        $payment = DB::table('payments')->where('invoice_id', $inv)->value('id');
        $this->openShift($this->lab, $this->lab['manager']);
        $req = $this->as($this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'refund', 'subject_id' => $payment, 'reason' => 'wrong test', 'payload' => ['amount' => 150, 'method' => 'card']])->assertCreated()->json('data');
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$req['id']}/approve")->assertOk();

        $this->assertSame('650.00', $this->arOf($inv));
        $this->assertSame('250.00', $this->sum('card_clearing'));

        // an overage at close: counted 40 against an expected 0
        $shift = DB::table('cashier_shifts')->where('user_id', $this->lab['manager']->id)->value('id');
        $this->as($this->lab['manager'])->postJson("/lab/shifts/{$shift}/close", ['counted_cash' => 40])->assertOk();
        $this->assertSame('-40.00', $this->sum('cash_over_short'));
        $this->assertSame('40.00', $this->balance($this->lab, 'cash', $this->lab['branch']->id, null, true));

        [$d, $c] = $this->ledgerTotals($this->lab);
        $this->assertSame($d, $c);
    }

    public function test_the_day_close_summary_is_read_only(): void
    {
        $this->openShift($this->lab);
        $this->placeOrder($this->lab, ['payments' => [['method' => 'cash', 'amount' => 300]]]);
        $before = DB::table('accounting_journal_entries')->count();
        $this->as($this->lab['accountant'])->getJson('/lab/day-close?date='.now()->toDateString())->assertOk();
        $this->assertSame($before, DB::table('accounting_journal_entries')->count());
    }

    /** The invariant behind the owner's rule: no money row exists without its ledger entry, and the books always balance. */
    public function test_no_money_row_in_the_system_lacks_its_ledger_entry(): void
    {
        $w = $this->runScenario($this->lab);
        $this->grant($this->lab['accountant'], 'finance.expense_create');
        $this->as($this->lab['accountant'])->postJson('/finance/money/entries', ['kind' => 'expense', 'category' => 'rent', 'amount' => 12000, 'method' => 'bank'])->assertCreated();
        $this->assertNotEmpty($w);

        $missing = function (string $label, string $sql) {
            $rows = DB::select($sql);
            $this->assertSame([], $rows, "{$label} without a journal entry: ".json_encode($rows));
        };
        $entry = fn (string $type) => "EXISTS (SELECT 1 FROM accounting_journal_entries e WHERE e.company_id = %s.company_id AND e.source_type = '{$type}' AND e.source_id = %s.id AND e.status = 'posted')";

        $missing('payments', 'SELECT id FROM payments x WHERE NOT '.sprintf($entry('payment'), 'x', 'x'));
        $missing('refunds', 'SELECT id FROM refunds x WHERE NOT '.sprintf($entry('refund'), 'x', 'x'));
        $missing('issued invoices', "SELECT id FROM invoices x WHERE x.status <> 'draft' AND x.issued_at IS NOT NULL AND x.total > 0 AND NOT ".sprintf($entry('invoice'), 'x', 'x'));
        $missing('paid commission payouts', "SELECT id FROM commission_payouts x WHERE x.status = 'paid' AND x.total_amount > 0 AND NOT ".sprintf($entry('commission_payout'), 'x', 'x'));
        $missing('closed shifts with a variance', "SELECT id FROM cashier_shifts x WHERE x.status = 'closed' AND x.counted_cash <> x.expected_cash AND NOT ".sprintf($entry('cashier_shift'), 'x', 'x'));
        $missing('goods receipts', 'SELECT id FROM goods_receipts x WHERE NOT '.sprintf($entry('goods_receipt'), 'x', 'x'));
        $missing('supplier / client payments', "SELECT id FROM accounting_party_payments x WHERE x.status = 'posted' AND NOT ".sprintf($entry('party_payment'), 'x', 'x'));
        $missing('money in / out entries', "SELECT id FROM finance_entries x WHERE x.status = 'posted' AND x.journal_entry_id IS NULL AND x.party_payment_id IS NULL AND NOT EXISTS (SELECT 1 FROM finance_entry_payments p WHERE p.finance_entry_id = x.id)");

        [$d, $c] = $this->ledgerTotals($this->lab);
        $this->assertSame($d, $c);
        $this->assertGreaterThan(0, (float) $d);
    }
}
