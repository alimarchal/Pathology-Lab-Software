<?php

namespace Tests\Feature\Performance;

use App\Models\Order\Order;
use App\Models\Party\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\BuildsLabFixtures;
use Tests\Support\CountsQueries;
use Tests\TestCase;

/**
 * N+1 guard on the list screens: the number of queries of a request must not depend on how many rows it returns.
 * (Model::preventLazyLoading() already fails lazy loads in test; this catches per-row queries written by hand, e.g. a subquery loop in a controller.)
 */
class QueryCountScalingTest extends TestCase
{
    use BuildsLabFixtures, CountsQueries, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab('Scaling Lab');
    }

    private function orders(int $n): void
    {
        $this->asSystem(function () use ($n) {
            for ($i = 0; $i < $n; $i++) {
                $patient = Patient::factory()->forBranch($this->lab['branch'])->create(['name' => 'Scaling Patient '.Str::random(4)]);
                $order = Order::factory()->forBranch($this->lab['branch'])->create(['patient_id' => $patient->id]);
                $item = $this->ins('order_items', ['company_id' => $this->lab['company']->id, 'order_id' => $order->id, 'item_type' => 'test', 'test_id' => $this->lab['hb']->id, 'list_price' => 300, 'status' => 'in_progress', 'tat_due_at' => now()->addDay()]);
                $this->ins('invoices', ['company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'invoice_no' => 'INV-'.Str::random(8), 'order_id' => $order->id, 'patient_id' => $patient->id,
                    'status' => 'issued', 'issued_at' => now(), 'subtotal' => 300]);
                $this->ins('notifications', ['company_id' => $this->lab['company']->id, 'type' => 'App\Notifications\StockAlert', 'notifiable_type' => 'App\Models\User', 'notifiable_id' => $this->lab['owner']->id, 'data' => json_encode(['message' => 'x'])]);
                unset($item);
            }
        });
    }

    /** @return array<string, string> */
    private function endpoints(): array
    {
        return [
            'orders list' => '/lab/orders',
            'orders list, filtered' => '/lab/orders?filter[status]=registered&filter[open]=1',
            'patient search by name' => '/lab/patients/search?q=Scaling',
            'invoice list' => '/lab/invoices',
            'worklist' => '/lab/worklist?filter[stage]=to_enter',
            'notifications inbox' => '/lab/notifications',
        ];
    }

    public function test_query_count_does_not_grow_with_the_number_of_rows_returned(): void
    {
        $this->orders(3);
        foreach ($this->endpoints() as $name => $uri) {
            $this->as($this->lab['owner'])->getJson($uri)->assertOk(); // warm: permission and role caches
        }
        $small = [];
        foreach ($this->endpoints() as $name => $uri) {
            $small[$name] = $this->countQueries(fn () => $this->as($this->lab['owner'])->getJson($uri)->assertOk());
        }

        $this->orders(14);
        foreach ($this->endpoints() as $name => $uri) {
            $big = $this->countQueries(fn () => $this->as($this->lab['owner'])->getJson($uri)->assertOk());
            if ($name === 'patient search by name') {
                // tiered search: a short result list adds the fuzzy fallback (transaction + SET LOCAL + one query), a full one does not; never per row
                $this->assertLessThanOrEqual($small[$name], $big, "{$name}: more queries with more rows (N+1?)");
                $this->assertLessThanOrEqual(4, $small[$name] - $big, "{$name}: fallback should cost at most 4 queries");
            } else {
                $this->assertSame($small[$name], $big, "{$name}: {$small[$name]} queries for 3 rows but {$big} for 17 (N+1?)");
            }
            $this->assertLessThanOrEqual(30, $big, "{$name}: too many queries");
        }
    }

    /** Regression: the capped-total / keyset helpers must accept Spatie's QueryBuilder (GET /lab/orders returned 500). */
    public function test_paginated_list_pages_answer_200_with_filters_and_page_parameter(): void
    {
        $this->orders(4);
        $uris = [
            '/lab/orders', '/lab/orders?page=2', '/lab/orders?page=1&per_page=2', '/lab/orders?filter[status]=registered&page=1',
            '/lab/orders?filter[open]=1&filter[unpaid]=1&page=2', '/lab/orders?filter[patient_name]=Scaling&sort=order_no',
            '/lab/orders?cursor=', '/lab/invoices', '/lab/invoices?page=2', '/lab/worklist', '/lab/worklist?filter[stage]=to_enter&page=2',
            '/lab/notifications?page=2', '/lab/patients/search?q=Scaling',
        ];
        foreach (['owner', 'manager', 'accountant'] as $role) {
            if (! isset($this->lab[$role])) {
                continue;
            }
            foreach ($uris as $uri) {
                $this->as($this->lab[$role])->getJson($uri)->assertSuccessful();
            }
        }
        foreach ($uris as $uri) {
            $this->as($this->lab['owner'])->getJson($uri)->assertOk();
        }
        $first = $this->as($this->lab['owner'])->getJson('/lab/orders?cursor=&per_page=2')->assertOk();
        $this->assertNotNull($first->json('data.orders.next_cursor') ?? $first->json('orders.next_cursor'));
    }

    public function test_the_unread_badge_poll_is_one_query(): void
    {
        $this->orders(5);
        $this->as($this->lab['owner'])->getJson('/lab/notifications/unread-count')->assertOk();
        $n = $this->countQueries(fn () => $this->as($this->lab['owner'])->getJson('/lab/notifications/unread-count')->assertOk()->assertJsonPath('data.unread', 5));
        $this->assertLessThanOrEqual(6, $n, 'auth + tenant bootstrap + 1 count');
    }
}
