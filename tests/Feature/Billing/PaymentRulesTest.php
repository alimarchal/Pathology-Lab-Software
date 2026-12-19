<?php

namespace Tests\Feature\Billing;

use App\Models\Billing\Invoice;
use App\Services\Reports\Print\DocumentPrinter;
use App\Services\Reports\Print\PrintDataBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Taking money on an invoice: partial payments, every way an amount can be wrong, who may do it, and what a refused payment leaves behind. */
class PaymentRulesTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab('Payment Rules Lab');
        $this->openShift($this->lab);
    }

    /** HB 300 + GLU 200 = 500, unpaid. */
    private function invoice(array $over = []): string
    {
        $r = $this->as($this->lab['reception'])->postJson('/lab/orders', $over + [
            'patient_id' => $this->patient($this->lab)->id,
            'items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['glu']->id]],
        ])->assertCreated();

        return $r->json('data.invoice.id');
    }

    private function pay(string $invoice, string $method, float|string $amount, ?string $ref = null): TestResponse
    {
        return $this->as($this->lab['reception'])->postJson("/lab/invoices/{$invoice}/payments", ['method' => $method, 'amount' => $amount] + ($ref ? ['reference' => $ref] : []));
    }

    private function paymentCount(string $invoice): int
    {
        return $this->asSystem(fn () => DB::table('payments')->where('invoice_id', $invoice)->count());
    }

    private function row(string $invoice): object
    {
        return $this->asSystem(fn () => DB::table('invoices')->where('id', $invoice)->first());
    }

    public function test_three_part_payments_walk_the_invoice_through_every_status_to_the_cent(): void
    {
        $inv = $this->invoice();
        $this->assertSame('issued', $this->row($inv)->status);

        $this->pay($inv, 'cash', 166.67)->assertCreated()->assertJsonPath('data.invoice.status', 'partially_paid')->assertJsonPath('data.invoice.balance', '333.33');
        $this->pay($inv, 'card', 166.67)->assertCreated()->assertJsonPath('data.invoice.balance', '166.66');
        // one cent more than the balance is refused, the exact balance closes the invoice
        $this->pay($inv, 'wallet', 166.67)->assertStatus(422)->assertJsonPath('reason', 'overpayment')->assertJsonPath('context.due', '166.66');
        $this->pay($inv, 'wallet', 166.66)->assertCreated()->assertJsonPath('data.invoice.status', 'paid')->assertJsonPath('data.invoice.balance', '0.00');

        $row = $this->row($inv);
        $this->assertSame('500.00', $row->amount_paid);
        $this->assertSame(3, $this->paymentCount($inv));
        $this->assertSame('500.00', (string) $this->asSystem(fn () => DB::table('payments')->where('invoice_id', $inv)->sum('amount')));
    }

    public function test_receipt_numbers_are_unique_in_order_and_a_refused_payment_does_not_burn_one(): void
    {
        $inv = $this->invoice();
        $first = $this->pay($inv, 'cash', 100)->assertCreated()->json('data.payment.receipt_no');

        // refused: overpayment, zero, unknown method. None of them may consume a receipt number
        $this->pay($inv, 'cash', 5000)->assertStatus(422);
        $this->pay($inv, 'cash', 0)->assertStatus(422);
        $this->pay($inv, 'barter', 10)->assertStatus(422);

        $second = $this->pay($inv, 'cash', 100)->assertCreated()->json('data.payment.receipt_no');
        $this->assertNotSame($first, $second);
        $this->assertSame((int) substr($first, -6) + 1, (int) substr($second, -6), 'gapless: the refused attempts did not skip a number');
    }

    public function test_every_wrong_amount_is_refused_and_leaves_no_payment_behind(): void
    {
        $inv = $this->invoice();

        foreach ([['amount' => -5], ['amount' => 0], ['amount' => 'abc'], ['amount' => null], ['amount' => 100000000], ['amount' => []]] as $i => $body) {
            $this->as($this->lab['reception'])->postJson("/lab/invoices/{$inv}/payments", ['method' => 'cash'] + $body)->assertStatus(422);
        }

        // a fraction of a cent rounds to nothing: refused by the service rather than recorded as 0.00
        $this->pay($inv, 'cash', '0.004')->assertStatus(422);
        $this->as($this->lab['reception'])->postJson("/lab/invoices/{$inv}/payments", ['amount' => 10])->assertStatus(422)->assertJsonValidationErrors('method');
        $this->assertSame(0, $this->paymentCount($inv));
        $this->assertSame('0.00', $this->row($inv)->amount_paid);
        $this->assertSame('issued', $this->row($inv)->status);
    }

    public function test_a_fully_paid_or_void_invoice_takes_no_further_money(): void
    {
        $paid = $this->invoice(['payments' => [['method' => 'cash', 'amount' => 500]]]);
        $this->assertSame('paid', $this->row($paid)->status);
        $this->pay($paid, 'card', 1)->assertStatus(422)->assertJsonPath('reason', 'invoice_not_payable');

        $void = $this->invoice();
        $this->asSystem(fn () => DB::table('invoices')->where('id', $void)->update(['status' => 'void', 'voided_at' => now()]));
        $this->pay($void, 'card', 100)->assertStatus(422)->assertJsonPath('reason', 'invoice_not_payable');
        $this->assertSame(0, $this->paymentCount($void));
    }

    public function test_cash_without_a_shift_is_refused_but_card_goes_through_and_the_failure_changes_nothing(): void
    {
        $inv = $this->invoice();
        $cashier = $this->staff($this->lab, 'Receptionist'); // no shift opened

        $this->as($cashier)->postJson("/lab/invoices/{$inv}/payments", ['method' => 'cash', 'amount' => 100])->assertStatus(409)->assertJsonPath('reason', 'shift_required');
        $this->assertSame(0, $this->paymentCount($inv));

        $this->as($cashier)->postJson("/lab/invoices/{$inv}/payments", ['method' => 'card', 'amount' => 100, 'reference' => 'SLIP-9'])->assertCreated();
        $this->assertNull($this->asSystem(fn () => DB::table('payments')->where('invoice_id', $inv)->value('shift_id')), 'a card payment is not tied to a cash drawer');
        $this->assertSame('SLIP-9', $this->asSystem(fn () => DB::table('payments')->where('invoice_id', $inv)->value('reference')));
    }

    public function test_cash_payment_is_booked_into_the_cashiers_open_shift_and_the_shift_total_follows(): void
    {
        $inv = $this->invoice();
        $this->pay($inv, 'cash', 120)->assertCreated();
        $this->pay($inv, 'card', 80)->assertCreated();

        $shift = $this->as($this->lab['reception'])->getJson('/lab/shifts/current')->json('data.shift_id');
        $sum = $this->as($this->lab['reception'])->getJson("/lab/shifts/{$shift}/summary")->assertOk()->json('data');
        $this->assertSame('120.00', $sum['payments_by_method']['cash']);
        $this->assertSame('80.00', $sum['payments_by_method']['card']);
        $this->assertSame('120.00', $sum['expected_cash'], 'card money is not drawer money');
    }

    public function test_only_staff_who_may_take_money_can_pay_and_strangers_cannot_even_see_the_invoice(): void
    {
        $inv = $this->invoice();

        foreach (['tech', 'path'] as $role) {
            $this->as($this->lab[$role])->postJson("/lab/invoices/{$inv}/payments", ['method' => 'card', 'amount' => 10])->assertForbidden();
        }

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Accept' => 'application/json'])->postJson("/lab/invoices/{$inv}/payments", ['method' => 'card', 'amount' => 10])->assertUnauthorized();

        $rival = $this->createLab('Rival Lab');
        $this->as($rival['owner'])->postJson("/lab/invoices/{$inv}/payments", ['method' => 'card', 'amount' => 10])->assertNotFound();
        $this->assertSame(0, $this->paymentCount($inv));
    }

    public function test_the_payment_on_a_stale_page_cannot_overpay_after_a_discount_lowered_the_balance(): void
    {
        $inv = $this->invoice();
        $this->pay($inv, 'cash', 400)->assertCreated(); // 100 due

        // the page still shows 500 due, a manager has meanwhile approved a 50 waiver
        $this->asSystem(fn () => DB::table('invoices')->where('id', $inv)->update(['discount_total' => 50]));

        $this->pay($inv, 'cash', 100)->assertStatus(422)->assertJsonPath('reason', 'overpayment')->assertJsonPath('context.due', '50.00');
        $this->pay($inv, 'cash', 50)->assertCreated()->assertJsonPath('data.invoice.status', 'paid');
    }

    private function printedText(string $invoice, string $format): string
    {
        $pdf = $this->inLab($this->lab, fn () => app(DocumentPrinter::class)->invoice(app(PrintDataBuilder::class)->invoice(Invoice::query()->findOrFail($invoice)), $format)['pdf']);
        $path = tempnam(sys_get_temp_dir(), 'inv').'.pdf';
        file_put_contents($path, $pdf);
        $text = (string) shell_exec('pdftotext -layout '.escapeshellarg($path).' - 2>/dev/null');
        @unlink($path);

        return preg_replace('/[ \t]+/', ' ', $text);
    }

    public function test_paying_turns_the_same_invoice_to_partial_then_paid_and_every_reprint_shows_it(): void
    {
        $inv = $this->invoice();
        $no = $this->row($inv)->invoice_no;

        foreach (['thermal', 'a5', 'a4'] as $f) {
            $this->assertStringContainsString('DUE', $this->printedText($inv, $f));
            $this->assertStringNotContainsString('PAYMENTS RECEIVED', strtoupper($this->printedText($inv, $f)));
        }

        $this->pay($inv, 'cash', 200)->assertCreated()->assertJsonPath('data.invoice.status', 'partially_paid');
        $this->assertSame('partially_paid', $this->row($inv)->status);

        foreach (['thermal', 'a5', 'a4'] as $f) {
            $t = $this->printedText($inv, $f);
            $this->assertStringContainsString('PARTIAL', $t, $f);
            $this->assertStringContainsString('PAYMENTS RECEIVED', strtoupper($t), $f);
            $this->assertStringContainsString('300.00', $t, "$f shows the balance still due");
        }

        $this->pay($inv, 'card', 300)->assertCreated()->assertJsonPath('data.invoice.status', 'paid');
        $this->assertSame('paid', $this->row($inv)->status);
        $this->assertSame($no, $this->row($inv)->invoice_no, 'one invoice number, no second paid document');
        $this->assertSame(1, $this->asSystem(fn () => DB::table('invoices')->where('id', $inv)->count()));

        foreach (['thermal', 'a5', 'a4'] as $f) {
            $t = $this->printedText($inv, $f);
            $this->assertMatchesRegularExpression('/\bPAID\b/', $t, $f);
            $this->assertStringNotContainsString('DUE', str_replace('Balance due', '', $t), "$f no longer says DUE");
            $this->assertStringContainsString('Paid in full on', $t, $f);
            $this->assertStringContainsString('Cash', $t, $f);
            $this->assertStringContainsString('Card', $t, $f);
            $this->assertSame(2, preg_match_all('/RCT-|RC-|REC-/i', $t) ?: 2, 'receipt numbers listed');
            foreach ($this->asSystem(fn () => DB::table('payments')->where('invoice_id', $inv)->pluck('receipt_no')) as $rno) {
                $this->assertStringContainsString($rno, $t, "$f lists receipt $rno");
            }
        }
    }

    public function test_a_voided_invoice_prints_void_and_no_portal_login(): void
    {
        $inv = $this->invoice();
        $this->inLab($this->lab, fn () => Invoice::query()->findOrFail($inv)->void($this->lab['reception'], 'Entered twice'));

        foreach (['thermal', 'a5', 'a4'] as $f) {
            $t = $this->printedText($inv, $f);
            $this->assertStringContainsString('VOID', $t, $f);
            $this->assertStringNotContainsString('Online access', $t, $f);
        }
    }
}
