<?php

namespace Database\Factories\Lab;

use App\Models\Company;
use App\Models\Lab\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Unit> */
class UnitFactory extends Factory
{
    protected $model = Unit::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'U'.fake()->unique()->numerify('####'),
        ];
    }
}
