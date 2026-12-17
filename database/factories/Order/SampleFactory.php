<?php

namespace Database\Factories\Order;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Lab\SampleType;
use App\Models\Order\Order;
use App\Models\Order\Sample;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Sample> */
class SampleFactory extends Factory
{
    protected $model = Sample::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->state(['company_id' => $a['company_id']]),
            'order_id' => fn (array $a) => Order::factory()->state(['company_id' => $a['company_id'], 'branch_id' => $a['branch_id']]),
            'sample_type_id' => fn (array $a) => SampleType::factory()->state(['company_id' => $a['company_id']]),
            'barcode' => 'S'.fake()->unique()->numerify('##########'),
        ];
    }
}
