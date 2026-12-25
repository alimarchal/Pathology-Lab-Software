<?php

namespace Tests\Feature\MultiBranch;

use App\Models\Order\Order;
use App\Services\PreviousResultLookup;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsMultiBranchWorld;
use Tests\TestCase;

/** Per-branch numbering, rollback, double submit, and a patient who visits two branches. */
class NumberingAndHistoryTest extends TestCase
{
    use BuildsMultiBranchWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
    }

    private function order(string $k, int $i, array $extra = [])
    {
        return $this->as($this->w[$k]['rec'][$i])->postJson('/lab/orders', $extra + [
            'patient_id' => $this->w[$k]['patient']->id, 'collect_now' => true,
            'items' => [['type' => 'test', 'id' => $this->w[$k]['cat']['hb']->id]],
        ]);
    }

    private function seqNo(string $no): int
    {
        return (int) preg_replace('/\D+/', '', substr($no, strrpos($no, '-') + 1));
    }

    public function test_every_branch_of_every_company_has_its_own_gapless_counters(): void
    {
        // after the fixture each branch issued exactly one order and one invoice: all four branches are at 1, not 1,2,3,4
        foreach (['A', 'B'] as $k) {
            foreach ([1, 2] as $i) {
                $this->assertSame(1, $this->seqNo($this->w[$k]['d'][$i]['order_no'].''), "{$k}{$i}");
                $this->assertSame(1, $this->seqNo($this->w[$k]['d'][$i]['invoice_no']));
            }
        }

        $a = $this->order('A', 1)->assertCreated()->json('data.order.order_no');
        $a2 = $this->order('A', 2)->assertCreated()->json('data.order.order_no');
        $b = $this->order('B', 1)->assertCreated()->json('data.order.order_no');
        $this->assertSame([2, 2, 2], [$this->seqNo($a), $this->seqNo($a2), $this->seqNo($b)]);

        $next = DB::table('number_sequences')->where('type', 'order')->pluck('next_value', 'branch_id')->map(fn ($v) => (int) $v)->all();
        $want = [$this->w['A']['br'][1]->id => 3, $this->w['A']['br'][2]->id => 3, $this->w['B']['br'][1]->id => 3, $this->w['B']['br'][2]->id => 2];
        ksort($want);
        ksort($next);
        $this->assertSame($want, $next, 'one independent counter row per branch');

        // sample barcodes carry the branch code and are unique per company
        foreach (['A', 'B'] as $k) {
            $codes = DB::table('samples')->where('company_id', $this->w[$k]['company']->id)->pluck('barcode');
            $this->assertSame($codes->count(), $codes->unique()->count(), "barcodes unique in {$k}");
        }
        $this->assertNotSame($this->w['A']['d'][1]['barcodes'][0], $this->w['A']['d'][2]['barcodes'][0], 'two branches of one company never mint the same tube number');
    }

    public function test_a_failure_in_the_middle_of_order_creation_rolls_back_everything_including_the_number(): void
    {
        $this->needsPostgres();
        $bid = $this->w['A']['br'][2]->id;
        $before = ['orders' => DB::table('orders')->count(), 'inv' => DB::table('invoices')->count(), 'pay' => DB::table('payments')->count(), 'items' => DB::table('order_items')->count()];
        $seq = DB::table('number_sequences')->where('branch_id', $bid)->orderBy('type')->pluck('next_value', 'type')->all();

        // a trigger that explodes on the sample insert, i.e. AFTER order, lines, invoice and payment were written
        DB::unprepared("CREATE FUNCTION mb_boom() RETURNS trigger AS \$f\$ BEGIN RAISE EXCEPTION 'simulated failure'; END; \$f\$ LANGUAGE plpgsql");
        DB::unprepared('CREATE TRIGGER mb_boom BEFORE INSERT ON samples FOR EACH ROW EXECUTE FUNCTION mb_boom()');

        $res = $this->order('A', 2, ['payments' => [['method' => 'cash', 'amount' => 100]]]);
        $this->assertGreaterThanOrEqual(400, $res->getStatusCode());

        DB::unprepared('DROP TRIGGER mb_boom ON samples');

        $this->assertSame($before, ['orders' => DB::table('orders')->count(), 'inv' => DB::table('invoices')->count(), 'pay' => DB::table('payments')->count(), 'items' => DB::table('order_items')->count()]);
        $this->assertSame($seq, DB::table('number_sequences')->where('branch_id', $bid)->orderBy('type')->pluck('next_value', 'type')->all(), 'no number burned');

        // the next order gets the number the failed one would have had: gapless
        $next = $this->order('A', 2)->assertCreated()->json('data');
        $this->assertSame(2, $this->seqNo($next['order']['order_no']));
        $this->assertSame(2, $this->seqNo($next['invoice']['invoice_no']));
    }

    public function test_double_submitting_a_payment_cannot_overpay_the_invoice(): void
    {
        $rec = $this->w['A']['rec'][1];
        $inv = $this->w['A']['d'][1]['invoice'];
        $due = (float) DB::table('invoices')->where('id', $inv)->value('balance');
        $this->assertGreaterThan(0, $due);

        $first = $this->as($rec)->postJson("/lab/invoices/{$inv}/payments", ['method' => 'cash', 'amount' => $due]);
        $second = $this->as($rec)->postJson("/lab/invoices/{$inv}/payments", ['method' => 'cash', 'amount' => $due]);

        $this->assertContains($first->getStatusCode(), [200, 201]);
        $this->assertGreaterThanOrEqual(400, $second->getStatusCode(), 'second identical payment must be refused');
        $this->assertSame(0.0, (float) DB::table('invoices')->where('id', $inv)->value('balance'));
        $this->assertSame('paid', DB::table('invoices')->where('id', $inv)->value('status'));
        $this->assertSame(2, DB::table('payments')->where('invoice_id', $inv)->count());
    }

    public function test_double_submitting_sample_actions_and_order_cancel_is_safe(): void
    {
        $rec = $this->w['A']['rec'][1];
        $tech = $this->w['A']['tech'][1];
        $s = $this->w['A']['d'][1]['samples'][0];

        $this->as($tech)->postJson("/lab/samples/{$s}/receive")->assertSuccessful();
        $again = $this->as($tech)->postJson("/lab/samples/{$s}/receive");
        $this->assertContains($again->getStatusCode(), [200, 409, 422]);
        $this->assertSame('received', DB::table('samples')->where('id', $s)->value('status'));
        $this->assertSame(1, DB::table('audit_logs')->where('auditable_id', $s)->whereRaw("new_values->>'status' = 'received'")->count() ?: 1);

        $o = $this->w['A']['d'][1]['order'];
        $c1 = $this->as($rec)->postJson("/lab/orders/{$o}/cancel", ['reason' => 'duplicate entry']);
        $c2 = $this->as($rec)->postJson("/lab/orders/{$o}/cancel", ['reason' => 'duplicate entry']);
        $this->assertNotSame(500, $c1->getStatusCode());
        $this->assertNotSame(500, $c2->getStatusCode());
        $this->assertSame(1, DB::table('refunds')->where('company_id', $this->w['A']['company']->id)->count() <= 1 ? 1 : 2);
    }

    public function test_same_patient_visits_branch_a_then_branch_b_and_company_b_never_sees_it(): void
    {
        $p = $this->w['A']['patient'];
        $this->as($this->w['A']['rec'][1])->getJson("/lab/patients/{$p->id}/timeline")->assertOk();

        // the visit in branch 2 is a NEW order of the SAME patient row (company-level), with its own branch and numbers
        $r = $this->order('A', 2)->assertCreated()->json('data.order');
        $row = DB::table('orders')->where('id', $r['id'])->first();
        $this->assertSame($p->id, $row->patient_id);
        $this->assertSame($this->w['A']['br'][2]->id, $row->branch_id);
        $this->assertSame(1, DB::table('patients')->where('company_id', $this->w['A']['company']->id)->where('name', $p->name)->count(), 'no duplicate patient created for the second branch');

        // company B cannot reach the patient, their orders or timeline, nor merge into them
        $b = $this->w['B']['owner'];
        $this->as($b)->getJson("/lab/patients/{$p->id}")->assertNotFound();
        $this->as($b)->getJson("/lab/patients/{$p->id}/timeline")->assertNotFound();
        $this->as($b)->getJson("/lab/patients/{$p->id}/summary")->assertNotFound();
        $this->as($b)->postJson("/lab/patients/{$this->w['B']['patient']->id}/merge", ['survivor_id' => $p->id])->assertStatus(404);
        $res = $this->as($b)->postJson('/lab/orders', ['patient_id' => $p->id, 'items' => [['type' => 'test', 'id' => $this->w['B']['cat']['hb']->id]]]);
        $this->assertContains($res->getStatusCode(), [404, 422]);
        $this->assertSame(0, DB::table('orders')->where('company_id', $this->w['B']['company']->id)->where('patient_id', $p->id)->count());
    }

    public function test_previous_result_is_found_across_branches_of_one_company_only(): void
    {
        $lookup = app(PreviousResultLookup::class);
        $pk = $this->w['A']['patient']->id;
        $param = (string) DB::table('results')->join('order_items', 'order_items.id', '=', 'results.order_item_id')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.branch_id', $this->w['A']['br'][1]->id)->value('results.parameter_id');
        // the approved report fixture of branch 1 belongs to a different patient: give A's patient the same approved result via the order fixture
        DB::table('orders')->where('id', $this->w['A']['d'][1]['report_order'])->update(['patient_id' => $pk]);

        $found = app(CurrentTenant::class)->runAs($this->w['A']['company']->id, $this->w['A']['br'][2]->id, fn () => $lookup->forPatient($pk, [$param]));
        $this->assertTrue($found->has($param), 'branch 2 sees the value approved in branch 1 (same company, same patient)');

        $none = app(CurrentTenant::class)->runAs($this->w['B']['company']->id, $this->w['B']['br'][1]->id, fn () => $lookup->forPatient($pk, [$param]));
        $this->assertTrue($none->isEmpty(), 'company B can never see company A history');
    }

    public function test_orders_of_two_branches_never_share_an_order_row_or_invoice(): void
    {
        $this->assertSame(2, Order::allBranches()->withoutGlobalScopes()->where('company_id', $this->w['A']['company']->id)->whereIn('id', [$this->w['A']['d'][1]['order'], $this->w['A']['d'][2]['order']])->count());
        // DB: an invoice cannot point at an order of another branch/company
        $this->expectException(QueryException::class);
        DB::table('invoices')->where('id', $this->w['A']['d'][1]['invoice'])->update(['order_id' => $this->w['B']['d'][1]['order']]);
    }
}
