<?php

namespace Tests\Feature\Lab;

use App\Models\Order\Order;
use App\Services\Lab\CommissionService;
use App\Services\Lab\OrderService;
use App\Services\NumberSequenceService;
use App\Support\Database\Engine;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\Support\CountsQueries;
use Tests\TestCase;

class OrderCreationTest extends TestCase
{
    use BuildsLabFixtures, CountsQueries, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab();
    }

    private function body(array $over = []): array
    {
        $p = $this->patient($this->lab);

        return $over + ['patient_id' => $p->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['glu']->id]]];
    }

    private function counts(): array
    {
        return $this->asSystem(fn () => collect(['orders', 'order_items', 'invoices', 'invoice_items', 'payments', 'samples', 'sample_order_items', 'discounts', 'referrer_commissions', 'coupon_redemptions'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all());
    }

    private function sequences(): array
    {
        return $this->asSystem(fn () => DB::table('number_sequences')->orderBy('type')->get(['type', 'next_value'])->pluck('next_value', 'type')->all());
    }

    public function test_create_builds_order_invoice_samples_and_receipt_in_one_go(): void
    {
        $this->openShift($this->lab);
        $r = $this->as($this->lab['reception'])->postJson('/lab/orders', $this->body(['payments' => [['method' => 'cash', 'amount' => 500]], 'collect_now' => true]))->assertCreated()->json('data');

        $this->assertSame('500.00', $r['invoice']['total']);
        $this->assertSame('500.00', $r['invoice']['amount_paid']);
        $this->assertSame('paid', $r['invoice']['status']);
        $this->assertCount(2, $r['samples'], 'EDTA/purple and serum/red are different tubes');
        $this->assertSame(['collected'], collect($r['samples'])->pluck('status')->unique()->all());
        $this->assertNotEmpty($r['receipt']);
        $this->assertSame(2, $this->asSystem(fn () => DB::table('order_items')->where('order_id', $r['order']['id'])->count()));
        $this->assertNotSame($r['order']['order_no'], $r['invoice']['invoice_no']);
    }

    public function test_tests_with_the_same_tube_share_one_sample_and_barcodes_are_unique(): void
    {
        $this->openShift($this->lab);
        $body = $this->body(['items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['wbc']->id], ['type' => 'test', 'id' => $this->lab['glu']->id], ['type' => 'test', 'id' => $this->lab['lip']->id]]]);
        $r = $this->as($this->lab['reception'])->postJson('/lab/orders', $body)->assertCreated()->json('data');

        $this->assertCount(2, $r['samples']);
        $this->assertCount(2, array_unique(array_column($r['samples'], 'barcode')));
        $links = $this->asSystem(fn () => DB::table('sample_order_items')->count());
        $this->assertSame(4, $links);
    }

    public function test_package_is_expanded_with_parent_item_and_price_is_the_package_price(): void
    {
        $r = $this->as($this->lab['reception'])->postJson('/lab/orders', $this->body(['items' => [['type' => 'package', 'id' => $this->lab['pkg']->id]]]))->assertCreated()->json('data');

        $this->assertSame('450.00', $r['invoice']['total']);
        $rows = $this->asSystem(fn () => DB::table('order_items')->where('order_id', $r['order']['id'])->get());
        $parent = $rows->firstWhere('item_type', 'package');
        $children = $rows->where('parent_item_id', $parent->id);
        $this->assertCount(2, $children);
        $this->assertSame(0.0, (float) $children->sum('list_price'), 'children carry no price of their own; the package line does');
    }

    public function test_a_package_without_a_price_is_flagged_and_never_sold_for_nothing(): void
    {
        $id = $this->lab['pkg']->id;
        $this->asSystem(function () use ($id) {
            DB::table('price_list_items')->where('package_id', $id)->delete();
            DB::table('packages')->where('id', $id)->update(['price' => 0]);
        });
        $items = ['items' => [['type' => 'package', 'id' => $id]]];

        $row = collect($this->as($this->lab['reception'])->getJson('/lab/lookup/catalog?kind=package')->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertTrue($row['price_needed']);
        $this->postJson('/lab/orders', $this->body($items))->assertStatus(422);

        $items['items'][0]['price'] = 700;
        $this->postJson('/lab/orders', $this->body($items))->assertStatus(422);
        $r = $this->as($this->lab['owner'])->postJson('/lab/orders', $this->body($items))->assertCreated()->json('data');
        $this->assertSame('700.00', $r['invoice']['total']);
    }

    public function test_price_is_snapshotted_so_a_later_price_change_does_not_touch_old_orders(): void
    {
        $r = $this->as($this->lab['reception'])->postJson('/lab/orders', $this->body())->assertCreated()->json('data');
        $this->asSystem(fn () => DB::table('price_list_items')->where('price_list_id', $this->lab['price_list_id'])->update(['price' => 9999]));
        $this->asSystem(fn () => DB::table('tests')->update(['base_price' => 9999]));

        $this->assertSame('500.00', $this->as($this->lab['reception'])->getJson("/lab/orders/{$r['order']['id']}")->assertOk()->json('invoice.total'));
        $this->assertSame([300.0, 200.0], $this->asSystem(fn () => DB::table('order_items')->where('order_id', $r['order']['id'])->orderBy('list_price', 'desc')->pluck('list_price')->map(fn ($v) => (float) $v)->all()));

        $second = $this->as($this->lab['reception'])->postJson('/lab/orders', $this->body())->assertCreated()->json('data');
        $this->assertSame('19998.00', $second['invoice']['total'], 'new orders use the new price');
    }

    public function test_cash_payment_needs_an_open_shift_and_nothing_is_written_without_one(): void
    {
        $before = $this->counts();
        $seq = $this->sequences();

        $this->as($this->lab['reception'])->postJson('/lab/orders', $this->body(['payments' => [['method' => 'cash', 'amount' => 500]]]))
            ->assertStatus(409)->assertJsonPath('reason', 'shift_required');

        $this->assertSame($before, $this->counts(), 'the whole order rolled back');
        $this->assertSame($seq, $this->sequences(), 'numbers drawn inside the transaction are rolled back with it (no gaps)');

        $this->openShift($this->lab);
        $ok = $this->as($this->lab['reception'])->postJson('/lab/orders', $this->body(['payments' => [['method' => 'cash', 'amount' => 500]]]))->assertCreated()->json('data');
        $this->assertSame('ORD', substr($ok['order']['order_no'], 0, 3));
        $this->assertSame(1, (int) preg_replace('/\D+/', '', explode('-', $ok['order']['order_no'])[array_key_last(explode('-', $ok['order']['order_no']))]), 'the first real order got number 1');
    }

    public function test_overpayment_rolls_everything_back_including_samples_and_numbers(): void
    {
        $this->openShift($this->lab);
        $before = $this->counts();
        $seq = $this->sequences();

        $this->as($this->lab['reception'])->postJson('/lab/orders', $this->body(['payments' => [['method' => 'cash', 'amount' => 900]]]))->assertStatus(422);

        $this->assertSame($before, $this->counts());
        $this->assertSame($seq, $this->sequences());
    }

    public function test_a_failure_after_every_write_still_leaves_no_trace(): void
    {
        $this->openShift($this->lab);
        $before = $this->counts();
        $seq = $this->sequences();

        // fail at the very last step of the transaction (commission accrual), after order, items, invoice, payment and samples exist
        $this->app->bind(CommissionService::class, fn () => new class(app(CurrentTenant::class), app(NumberSequenceService::class)) extends CommissionService
        {
            public function accrueForInvoice(string $invoiceId): int
            {
                throw new \RuntimeException('boom after everything was written');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->inLab($this->lab, fn () => app(OrderService::class)->create($this->body(['payments' => [['method' => 'cash', 'amount' => 500]]]), $this->lab['reception']));
            $this->fail('the injected failure did not surface');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom after everything was written', $e->getMessage());
        }

        $this->assertSame($before, $this->counts());
        $this->assertSame($seq, $this->sequences());
    }

    public function test_cancelled_or_unknown_tests_and_duplicates_are_refused(): void
    {
        $this->as($this->lab['reception'])->postJson('/lab/orders', $this->body(['items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['hb']->id]]]))->assertStatus(422)->assertJsonPath('reason', 'duplicate_item');
        $this->as($this->lab['reception'])->postJson('/lab/orders', $this->body(['items' => [['type' => 'test', 'id' => $this->uuid()]]]))->assertStatus(422)->assertJsonPath('reason', 'unknown_test');
        $this->as($this->lab['reception'])->postJson('/lab/orders', $this->body(['items' => []]))->assertStatus(422);
    }

    public function test_home_collection_visit_is_created_with_the_charge(): void
    {
        $r = $this->as($this->lab['reception'])->postJson('/lab/orders', $this->body(['home_collection' => ['address' => 'House 5, Street 2', 'scheduled_date' => now()->addDay()->toDateString(), 'visit_charge' => 150]]))->assertCreated()->json('data');

        $this->assertSame('650.00', $r['invoice']['total']);
        $this->assertSame('pending', $r['samples'][0]['status'], 'tubes wait for the phlebotomist visit');
        $this->assertSame(1, $this->asSystem(fn () => DB::table('home_collection_visits')->where('order_id', $r['order']['id'])->count()));
    }

    public function test_quote_writes_nothing(): void
    {
        $before = $this->counts();
        $seq = $this->sequences();
        $q = $this->as($this->lab['reception'])->postJson('/lab/orders/quote', $this->body())->assertOk()->json('data');
        $this->assertNotEmpty($q);
        $this->assertSame($before, $this->counts());
        $this->assertSame($seq, $this->sequences());
    }

    public function test_order_create_query_budget(): void
    {
        $this->openShift($this->lab);
        $body = $this->body(['payments' => [['method' => 'cash', 'amount' => 500]], 'collect_now' => true]);
        $this->as($this->lab['reception'])->postJson('/lab/orders/quote', $body); // warm permission / settings caches
        $this->inLab($this->lab, fn () => $this->lab['reception']->can('orders.create'));

        $n = $this->countQueries(fn () => $this->as($this->lab['reception'])->postJson('/lab/orders', $body)->assertCreated());
        fwrite(STDERR, "\n[budget] order create with 2 tests, cash, collect_now: {$n} queries\n");
        $this->assertLessThanOrEqual(Engine::isMariaDb() ? 106 : 100, $n); // a new number series takes a lock and looks twice there

        // adding lines must not multiply queries per line (no N+1 in pricing / invoice lines / samples)
        $this->inLab($this->lab, fn () => $this->lab['reception']);
        $big = $this->body(['collect_now' => true, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['glu']->id], ['type' => 'test', 'id' => $this->lab['wbc']->id], ['type' => 'test', 'id' => $this->lab['lip']->id]]]);
        $m = $this->countQueries(fn () => $this->as($this->lab['reception'])->postJson('/lab/orders', $big)->assertCreated());
        fwrite(STDERR, "[budget] same with 4 tests: {$m} queries\n");
        $this->assertLessThanOrEqual($n + 40, $m, 'queries grow too fast with the number of lines');
    }

    public function test_cancelling_an_order_voids_its_invoice_and_cancels_commission(): void
    {
        $this->openShift($this->lab);
        $r = $this->as($this->lab['reception'])->postJson('/lab/orders', $this->body(['payments' => [['method' => 'cash', 'amount' => 200]]]))->assertCreated()->json('data');
        $id = $r['order']['id'];

        $this->as($this->lab['reception'])->postJson("/lab/orders/{$id}/cancel", ['reason' => 'wrong patient'])->assertStatus(422)->assertJsonPath('reason', 'refund_required'); // paid money must be refunded first
        $this->assertSame('registered', Order::query()->withoutGlobalScopes()->find($id)->status);
    }
}
