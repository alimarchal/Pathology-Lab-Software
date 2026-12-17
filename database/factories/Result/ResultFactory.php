<?php

namespace Database\Factories\Result;

use App\Models\Catalog\TestParameter;
use App\Models\Company;
use App\Models\Order\OrderItem;
use App\Models\Result\Result;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Result> */
class ResultFactory extends Factory
{
    protected $model = Result::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'order_item_id' => fn (array $a) => OrderItem::factory()->state(['company_id' => $a['company_id']]),
            'parameter_id' => fn (array $a) => TestParameter::factory()->state(['company_id' => $a['company_id']]),
        ];
    }
}
