<?php

namespace Tests\Feature\Billing;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AssertsPostgresRejects;
use Tests\Support\BuildsLabFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/** Invoice, order and receipt numbers: one gapless series per branch and year, never reused, never burnt by a failed attempt. */
class InvoiceNumberingTest extends TestCase
{
    use AssertsPostgresRejects, BuildsLabFixtures, BuildsSplitFixtures, RefreshDatabase;

    private array $lab;

    private $east;

    private $eastRec;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab('Numbering Lab');
        $this->east = $this->secondBranch($this->lab);
        $this->asSystem(fn () => DB::table('branches')->where('id', $this->east->id)->update(['numbering_prefix' => 'EST']));
        $this->eastRec = $this->staff($this->lab, 'Receptionist', $this->east);
        $this->openShift($this->lab);
        $this->asSystem(fn () => $this->ins('cashier_shifts', ['company_id' => $this->lab['company']->id, 'branch_id' => $this->east->id, 'user_id' => $this->eastRec->id, 'status' => 'open', 'opened_at' => now(), 'opening_cash' => 0]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sell(object $rec, array $over = []): TestResponse
    {
        return $this->as($rec)->postJson('/lab/orders', $over + [
            'patient_id' => $this->patient($this->lab)->id,
            'items' => [['type' => 'test', 'id' => $this->lab['hb']->id]],
        ]);
    }

    private function serial(string $no): int
    {
        return (int) preg_replace('/\D+.*?(\d+)$/', '$1', $no);
    }

    public function test_each_branch_counts_its_own_invoices_from_one_and_the_prefixes_tell_them_apart(): void
    {
        $main = [];
        $east = [];
        foreach ([1, 2, 3] as $i) {
            $main[] = $this->sell($this->lab['reception'])->assertCreated()->json('data.invoice.invoice_no');
            if ($i < 3) {
                $east[] = $this->sell($this->eastRec)->assertCreated()->json('data.invoice.invoice_no');
            }
        }

        $this->assertSame([1, 2, 3], array_map(fn ($n) => $this->serial($n), $main), 'MAIN: gapless 1..3');
        $this->assertSame([1, 2], array_map(fn ($n) => $this->serial($n), $east), 'EAST starts again at 1, it is not a continuation of MAIN');
        $this->assertSame([], array_intersect($main, $east), 'the numbers printed on paper never collide across branches');
        $this->assertStringStartsWith('EST-', $east[0]);
        $this->assertStringStartsNotWith('EST-', $main[0]);
    }

    public function test_a_refused_order_does_not_burn_an_order_or_invoice_number(): void
    {
        $first = $this->sell($this->lab['reception'])->assertCreated()->json('data');

        $this->sell($this->lab['reception'], ['coupon_code' => 'NO-SUCH-COUPON'])->assertStatus(422);
        $this->sell($this->lab['reception'], ['items' => [['type' => 'test', 'id' => $this->uuid()]]])->assertStatus(422);
        $this->sell($this->lab['reception'], ['payments' => [['method' => 'card', 'amount' => 99999]]])->assertStatus(422); // overpay on creation

        $next = $this->sell($this->lab['reception'])->assertCreated()->json('data');
        $this->assertSame($this->serial($first['invoice']['invoice_no']) + 1, $this->serial($next['invoice']['invoice_no']));
        $this->assertSame($this->serial($first['order']['order_no']) + 1, $this->serial($next['order']['order_no']));
        $this->assertSame(2, $this->asSystem(fn () => DB::table('invoices')->count()));
        $this->assertSame(2, $this->asSystem(fn () => DB::table('orders')->count()));
    }

    public function test_the_series_restarts_on_the_first_of_january_and_the_year_is_part_of_the_number(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-31 10:00:00', 'UTC'));
        $dec = $this->sell($this->lab['reception'])->assertCreated()->json('data.invoice.invoice_no');
        Carbon::setTestNow(Carbon::parse('2027-01-01 10:00:00', 'UTC'));
        $jan = $this->sell($this->lab['reception'])->assertCreated()->json('data.invoice.invoice_no');
        $jan2 = $this->sell($this->lab['reception'])->assertCreated()->json('data.invoice.invoice_no');

        $this->assertStringContainsString('-26-', $dec);
        $this->assertStringContainsString('-27-', $jan);
        $this->assertSame(1, $this->serial($dec));
        $this->assertSame(1, $this->serial($jan));
        $this->assertSame(2, $this->serial($jan2));
        $this->assertNotSame($dec, $jan);
    }

    public function test_the_database_refuses_a_duplicate_invoice_number_inside_a_branch_but_allows_it_in_another(): void
    {
        $invoice = $this->sell($this->lab['reception'])->assertCreated()->json('data.invoice');
        $row = $this->asSystem(fn () => (array) DB::table('invoices')->where('id', $invoice['id'])->first());
        $clone = fn (string $branch) => array_diff_key(array_merge($row, ['id' => $this->uuid(), 'branch_id' => $branch, 'order_id' => $row['order_id']]), ['total' => 1, 'balance' => 1]);

        $this->assertPgRejects(fn () => DB::table('invoices')->insert($clone($this->lab['branch']->id)), 'invoices_no_uq');

        // the same printed number in another branch is a different document
        $this->asSystem(fn () => DB::table('invoices')->insert($clone($this->east->id)));
        $this->assertSame(2, $this->asSystem(fn () => DB::table('invoices')->where('invoice_no', $invoice['invoice_no'])->count()));
    }

    public function test_receipts_and_refunds_have_their_own_series_per_branch(): void
    {
        $a = $this->sell($this->lab['reception'], ['payments' => [['method' => 'card', 'amount' => 100]]])->assertCreated()->json('data.invoice.id');
        $b = $this->sell($this->eastRec, ['payments' => [['method' => 'card', 'amount' => 100]]])->assertCreated()->json('data.invoice.id');
        $this->as($this->lab['reception'])->postJson("/lab/invoices/{$a}/payments", ['method' => 'card', 'amount' => 50])->assertCreated();

        $receipts = fn (string $inv) => $this->asSystem(fn () => DB::table('payments')->where('invoice_id', $inv)->orderBy('receipt_no')->pluck('receipt_no')->all());
        $this->assertSame([1, 2], array_map(fn ($n) => $this->serial($n), $receipts($a)));
        $this->assertSame([1], array_map(fn ($n) => $this->serial($n), $receipts($b)), 'EAST receipt 1 is not 3');
        $this->assertStringStartsWith('EST-', $receipts($b)[0]);
    }
}
