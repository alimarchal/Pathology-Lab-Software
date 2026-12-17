<?php

namespace Database\Factories\Lab;

use App\Models\Company;
use App\Models\Lab\Department;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Department> */
class DepartmentFactory extends Factory
{
    protected $model = Department::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'D'.fake()->unique()->numerify('####'),
            'name' => fake()->unique()->words(2, true),
        ];
    }
}
