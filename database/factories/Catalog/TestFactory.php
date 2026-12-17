<?php

namespace Database\Factories\Catalog;

use App\Models\Catalog\Test;
use App\Models\Company;
use App\Models\Lab\Department;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Test> */
class TestFactory extends Factory
{
    protected $model = Test::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'department_id' => fn (array $a) => Department::factory()->state(['company_id' => $a['company_id']]),
            'code' => 'T'.fake()->unique()->numerify('#####'),
            'name' => fake()->unique()->words(3, true),
        ];
    }
}
