<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Branch> */
class BranchFactory extends Factory
{
    protected $model = Branch::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'B'.fake()->unique()->numerify('####'),
            'name' => fake()->city().' Branch',
            'city' => fake()->city(),
        ];
    }

    public function main(): static
    {
        return $this->state(['code' => 'MAIN', 'name' => 'Main Branch', 'is_main' => true]);
    }
}
