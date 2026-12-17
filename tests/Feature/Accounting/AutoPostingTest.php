<?php

namespace Tests\Feature\Accounting;

use App\Events\Accounting\AccountingSourceChanged;
use App\Models\Billing\Invoice;
use App\Services\Accounting\AccountRoles;
use App\Services\Accounting\AutoPoster;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Every billing / stock event reaches the ledger by itself, balanced, once, and ties to its sub-ledger. */
class AutoPostingTest extends TestCase
{
    use BuildsAccountingWorld, BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    private array $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootAccounting();
        $this->w = $this->runScenario($this->lab);
        $this->w['grn'] = (string) DB::table('goods_receipts')->value('id');
    }

    private function entries(string $type, ?string $id = null)
    {
        return DB::table('accounting_journal_entries')->where('company_id', $this->lab['company']->id)->where('source_type', $type)->when($id, fn ($q) => $q->where('source_id', $id))->orderBy('chain_seq')->get();
    }

    private function sum(string $role, ?string $refType = null, ?string $refId = null, ?string $partyEntity = null): string
    {
        $q = DB::table('accounting_journal_entry_lines')->where('company_id', $this->lab['company']->id)->where('is_posted', true)->where('account_id', $this->role($this->lab, $role))
            ->when($refType, fn ($q) => $q->where('ref_type', $refType))->when($refId, fn ($q) => $q->where('ref_id', $refId));

        return number_format((float) $q->sum(DB::raw('debit - credit')), 2, '.', '');
    }

    public function test_each_event_posts_one_balanced_entry_with_the_expected_voucher_type(): void
    {
        $expected = ['invoice' => 'SV', 'payment' => 'RV', 'refund' => 'PV', 'commission_payout' => 'CM', 'goods_receipt' => 'PU', 'stock_movement' => 'SJ', 'party_payment' => 'PV', 'cashier_shift' => 'CV'];
        foreach ($expected as $type => $voucher) {
            $rows = $this->entries($type);
            $this->assertGreaterThan(0, $rows->count(), "no entry for {$type}");
            foreach ($rows as $e) {
                $this->assertStringStartsWith($voucher.'-', $e->voucher_number, $type);
                $lines = DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $e->id)->get();
                $this->assertGreaterThanOrEqual(2, $lines->count());
                $this->assertEqualsWithDelta((float) $lines->sum('debit'), (float) $lines->sum('credit'), 0.0001, "{$type} {$e->voucher_number} unbalanced");
            }
        }

        [$d, $c] = $this->ledgerTotals($this->lab);
        $this->assertSame($d, $c);
    }

    public function test_every_invoice_receivable_ties_to_its_open_balance(): void
    {
        $invoices = DB::table('invoices')->where('company_id', $this->lab['company']->id)->get();
        $this->assertCount(4, $invoices);

        foreach ($invoices as $inv) {
            $open = round((float) $inv->total - (float) $inv->amount_paid, 2);
            $ledger = (float) DB::table('accounting_journal_entry_lines')->where('company_id', $this->lab['company']->id)->where('is_posted', true)->where('ref_type', 'invoice')->where('ref_id', $inv->id)->sum(DB::raw('debit - credit'));
            $this->assertEqualsWithDelta($open, $ledger, 0.001, "invoice {$inv->invoice_no}");
        }

        $this->assertSame('1000.00', $this->sum('ar') === '100.00' && $this->sum('ar_corporate') === '900.00' ? '1000.00' : 'mismatch');
    }

    public function test_discount_commission_advance_and_cash_variance_land_in_their_accounts(): void
    {
        $this->assertSame('20.00', $this->sum('discount_allowed'));
        $this->assertSame('-100.00', $this->sum('customer_advances'));
        $this->assertSame('48.00', $this->sum('commission_expense'));
        // accrued 48, paid out 48 in cash -> nothing left to pay
        $this->assertSame('0.00', $this->sum('commission_payable'));
        $this->assertSame('10.00', $this->sum('cash_over_short'));
        $this->assertSame('200.00', $this->sum('reagent_expense'));
        $this->assertSame('800.00', $this->sum('inventory'));
        $this->assertSame('-400.00', $this->sum('ap'));
        // the supplier payment is allocated to the goods receipt it settles
        $this->assertSame('-400.00', $this->sum('ap', 'goods_receipt', $this->w['grn']));
    }

    public function test_money_lands_in_the_right_register_per_tender(): void
    {
        $b = $this->lab['branch']->id;
        // cash: 200 received - 100 refunded + 100 advance - 48 commission payout - 10 short
        $this->assertSame('142.00', $this->balance($this->lab, 'cash', $b, null, true));
        $this->assertSame('280.00', $this->balance($this->lab, 'card_clearing'));
        $this->assertSame('250.00', $this->balance($this->lab, 'wallet'));
        // bank: 450 transfer in, 600 supplier payment out
        $this->assertSame('-150.00', $this->balance($this->lab, 'bank'));
    }

    public function test_resyncing_a_source_is_idempotent(): void
    {
        $before = DB::table('accounting_journal_entries')->count();
        $this->inLab($this->lab, function () {
            foreach ([['invoice', $this->w['invoice_a']], ['invoice', $this->w['invoice_c']], ['goods_receipt', $this->w['grn']], ['cashier_shift', $this->w['shift']]] as [$type, $id]) {
                event(new AccountingSourceChanged($this->lab['company']->id, $type, $id));
                app(AutoPoster::class)->sync($this->lab['company']->id, $type, $id);
            }
        });

        $this->assertSame($before, DB::table('accounting_journal_entries')->count());

        $dupes = count(DB::select('select 1 from accounting_journal_entries where source_type is not null group by company_id, source_type, source_id, source_event having count(*) > 1'));
        $this->assertSame(0, $dupes);
    }

    public function test_the_database_refuses_a_second_entry_for_the_same_source_event(): void
    {
        $e = (array) DB::table('accounting_journal_entries')->where('source_type', 'goods_receipt')->first();
        $this->expectException(QueryException::class);
        DB::transaction(function () use ($e) {
            $dup = array_merge($e, ['id' => (string) Str::uuid7(), 'status' => 'draft', 'posted_at' => null, 'voucher_number' => null, 'chain_seq' => null, 'previous_hash' => null, 'entry_hash' => null]);
            DB::table('accounting_journal_entries')->insert($dup);
        });
    }

    public function test_voiding_an_invoice_posts_an_adjustment_that_removes_it_from_the_books(): void
    {
        $id = $this->w['invoice_c'];
        $this->inLab($this->lab, fn () => Invoice::query()->findOrFail($id)->void($this->lab['manager'], 'entered twice'));

        $this->assertSame('0.00', number_format((float) DB::table('accounting_journal_entry_lines')->where('ref_type', 'invoice')->where('ref_id', $id)->where('is_posted', true)->sum(DB::raw('debit - credit')), 2, '.', ''));
        $this->assertSame('0.00', $this->sum('ar_corporate'));
        $this->assertGreaterThan(1, $this->entries('invoice', $id)->count());

        [$d, $c] = $this->ledgerTotals($this->lab);
        $this->assertSame($d, $c);
        // the original entry is untouched (adjustment, not edit)
        $this->assertSame('issued', $this->entries('invoice', $id)->first()->source_event);
    }

    public function test_a_posting_failure_rolls_the_billing_event_back(): void
    {
        DB::table('accounting_account_roles')->where('company_id', $this->lab['company']->id)->where('role', 'ar')->delete();
        app(AccountRoles::class)->forget();
        $invoices = DB::table('invoices')->count();
        $orders = DB::table('orders')->count();

        $response = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $this->patient($this->lab)->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id]]]);

        $this->assertGreaterThanOrEqual(400, $response->status());
        $this->assertSame($invoices, DB::table('invoices')->count());
        $this->assertSame($orders, DB::table('orders')->count());
    }

    public function test_a_company_without_a_chart_is_left_alone(): void
    {
        $this->forgetLogin();
        $other = $this->bootLab('Plain Lab');
        $this->openShift($other);
        $this->placeOrder($other, [], $other['reception']);

        $this->assertSame(0, DB::table('accounting_journal_entries')->where('company_id', $other['company']->id)->count());
        $this->assertSame(1, DB::table('invoices')->where('company_id', $other['company']->id)->count());
    }
}
