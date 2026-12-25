<?php

namespace Tests\Feature\Billing;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/**
 * Double-submit and races on money, with real OS processes (each one its own database connection). No RefreshDatabase: its transaction would hide
 * the rows from the workers, so committed data is removed in tearDown.
 */
class PaymentConcurrencyTest extends TestCase
{
    use BuildsLabFixtures;

    private ?array $lab = null;

    protected function tearDown(): void
    {
        if ($this->lab !== null) {
            $this->wipeCommittedData();
            $this->lab = null;
        }

        parent::tearDown();
    }

    /** @param  list<list<string>>  $jobs  argv of each worker (without the start time) */
    private function race(array $jobs): array
    {
        $startAt = microtime(true) + 3.0;
        $env = array_merge(getenv(), $_ENV, [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => config('database.default'), 'DB_HOST' => config('database.connections.'.config('database.default').'.host'), 'DB_PORT' => (string) config('database.connections.'.config('database.default').'.port'),
            'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'), 'DB_USERNAME' => config('database.connections.'.config('database.default').'.username'),
            'DB_PASSWORD' => config('database.connections.'.config('database.default').'.password'), 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ]);

        $procs = [];
        foreach ($jobs as $i => $args) {
            $p = proc_open([PHP_BINARY, base_path('tests/Support/payment_worker.php'), ...$args, sprintf('%.6F', $startAt)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            $this->assertIsResource($p, "worker {$i} failed to start");
            $procs[$i] = [$p, $pipes];
        }

        $results = [];
        foreach ($procs as $i => [$p, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($p), "worker {$i} crashed:\n{$stderr}\n{$stdout}");
            $d = json_decode(trim(strrchr("\n".trim($stdout), "\n")), true);
            $this->assertIsArray($d, "worker {$i}: no result\n{$stdout}\n{$stderr}");
            $this->assertSame([], $d['errors'], "worker {$i} errors");
            $results[] = $d;
        }

        return $results;
    }

    private function unpaidInvoice(): string
    {
        $this->lab = $this->bootLab('Payment Race Lab');
        $this->openShift($this->lab);
        $r = $this->as($this->lab['reception'])->postJson('/lab/orders', [
            'patient_id' => $this->patient($this->lab)->id,
            'items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['glu']->id]],
        ])->assertCreated();

        return $r->json('data.invoice.id');
    }

    public function test_the_same_full_payment_submitted_by_four_tills_at_once_is_taken_exactly_once(): void
    {
        $inv = $this->unpaidInvoice();
        $tills = [$this->lab['reception'], $this->staff($this->lab, 'Receptionist'), $this->staff($this->lab, 'Receptionist'), $this->staff($this->lab, 'Receptionist')];
        foreach (array_slice($tills, 1) as $t) {
            $this->openShift($this->lab, $t);
        }

        $res = $this->race(array_map(fn ($u) => ['pay', $this->lab['company']->id, $this->lab['branch']->id, $u->id, $inv, 'cash', '500.00'], $tills));

        $ok = array_merge(...array_column($res, 'ok'));
        $refused = array_merge(...array_column($res, 'refused'));
        $this->assertCount(1, $ok, 'exactly one of the identical payments wins');
        $this->assertCount(3, $refused);
        $this->assertEqualsCanonicalizing(['invoice_not_payable', 'invoice_not_payable', 'invoice_not_payable'], $refused, 'the losers see an already paid invoice');

        $this->assertSame(1, DB::table('payments')->where('invoice_id', $inv)->count());
        $this->assertSame('500.00', DB::table('invoices')->where('id', $inv)->value('amount_paid'));
        $this->assertSame('paid', DB::table('invoices')->where('id', $inv)->value('status'));
    }

    public function test_parallel_part_payments_never_add_up_to_more_than_the_invoice_and_receipts_stay_unique(): void
    {
        $inv = $this->unpaidInvoice();
        $tills = [$this->lab['reception']];
        for ($i = 0; $i < 3; $i++) {
            $tills[] = $u = $this->staff($this->lab, 'Receptionist');
            $this->openShift($this->lab, $u);
        }

        // 4 x 200 against a 500 balance: at most two of them fit, and the third one that fits is the 100 that is left, so exactly two win
        $res = $this->race(array_map(fn ($u) => ['pay', $this->lab['company']->id, $this->lab['branch']->id, $u->id, $inv, 'cash', '200.00'], $tills));

        $ok = array_merge(...array_column($res, 'ok'));
        $this->assertCount(2, $ok);
        $this->assertCount(2, array_merge(...array_column($res, 'refused')));
        $this->assertCount(2, array_unique($ok), 'receipt numbers are unique');
        $this->assertSame('400.00', DB::table('invoices')->where('id', $inv)->value('amount_paid'));
        $this->assertSame('partially_paid', DB::table('invoices')->where('id', $inv)->value('status'));
        $this->assertLessThanOrEqual((float) DB::table('invoices')->where('id', $inv)->value('total'), (float) DB::table('payments')->where('invoice_id', $inv)->sum('amount'));
    }

    public function test_a_refund_request_approved_by_two_managers_at_once_refunds_the_money_once(): void
    {
        $inv = $this->unpaidInvoice();
        $this->as($this->lab['reception'])->postJson("/lab/invoices/{$inv}/payments", ['method' => 'card', 'amount' => 500])->assertCreated();
        $payment = DB::table('payments')->where('invoice_id', $inv)->value('id');
        $req = $this->as($this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'refund', 'subject_id' => $payment, 'reason' => 'doctor cancelled', 'payload' => ['amount' => 500, 'method' => 'card']])->assertCreated()->json('data.id');

        $m1 = $this->lab['manager'];
        $m2 = $this->staff($this->lab, 'Branch Manager');
        $res = $this->race([
            ['approve', $this->lab['company']->id, $this->lab['branch']->id, $m1->id, $req],
            ['approve', $this->lab['company']->id, $this->lab['branch']->id, $m2->id, $req],
        ]);

        $this->assertCount(1, array_merge(...array_column($res, 'ok')), 'one approval wins '.json_encode($res));
        $this->assertSame(['request_decided'], array_merge(...array_column($res, 'refused')));
        $this->assertSame(1, DB::table('refunds')->where('payment_id', $payment)->count());
        $this->assertSame('0.00', DB::table('invoices')->where('id', $inv)->value('amount_paid'));
    }
}
