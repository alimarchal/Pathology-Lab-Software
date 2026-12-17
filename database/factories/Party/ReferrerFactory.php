<?php

namespace Database\Factories\Party;

use App\Models\Company;
use App\Models\Party\Referrer;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Referrer> */
class ReferrerFactory extends Factory
{
    protected $model = Referrer::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'R'.fake()->unique()->numerify('#####'),
            'name' => 'Dr. '.fake()->name(),
        ];
    }
}
