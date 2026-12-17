<?php

namespace Database\Factories\Catalog;

use App\Models\Catalog\Test;
use App\Models\Catalog\TestParameter;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TestParameter> */
class TestParameterFactory extends Factory
{
    protected $model = TestParameter::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'test_id' => fn (array $a) => Test::factory()->state(['company_id' => $a['company_id']]),
            'code' => 'P'.fake()->unique()->numerify('#####'),
            'name' => fake()->words(2, true),
            'result_type' => 'numeric',
            'decimals' => 1,
        ];
    }

    public function text(?string $default = null): static
    {
        return $this->state(['result_type' => 'text', 'decimals' => null] + ($default === null ? [] : ['allow_default' => true, 'default_value' => $default]));
    }
}
