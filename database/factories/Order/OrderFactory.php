<?php

namespace Database\Factories\Order;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Order\Order;
use App\Models\Party\Patient;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Order> */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->state(['company_id' => $a['company_id']]),
            'order_no' => 'ORD-'.fake()->unique()->numerify('########'),
            'patient_id' => fn (array $a) => Patient::factory()->state(['company_id' => $a['company_id'], 'registered_branch_id' => $a['branch_id']]),
        ];
    }

    public function forBranch(Branch $branch): static
    {
        return $this->state(['company_id' => $branch->company_id, 'branch_id' => $branch->id]);
    }
}
