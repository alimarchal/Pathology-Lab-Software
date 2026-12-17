<?php

namespace Database\Factories\Order;

use App\Models\Catalog\Test;
use App\Models\Company;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<OrderItem> */
class OrderItemFactory extends Factory
{
    protected $model = OrderItem::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'order_id' => fn (array $a) => Order::factory()->state(['company_id' => $a['company_id']]),
            'item_type' => 'test',
            'test_id' => fn (array $a) => Test::factory()->state(['company_id' => $a['company_id']]),
            'list_price' => fake()->randomElement([300, 450, 800, 1200]),
        ];
    }
}
