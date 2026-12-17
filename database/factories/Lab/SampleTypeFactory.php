<?php

namespace Database\Factories\Lab;

use App\Models\Company;
use App\Models\Lab\SampleType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SampleType> */
class SampleTypeFactory extends Factory
{
    protected $model = SampleType::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'ST'.fake()->unique()->numerify('####'),
            'name' => fake()->unique()->words(2, true),
        ];
    }
}
