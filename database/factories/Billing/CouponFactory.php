<?php

namespace Database\Factories\Billing;

use App\Models\Billing\Coupon;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Coupon> */
class CouponFactory extends Factory
{
    protected $model = Coupon::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => strtoupper(fake()->unique()->bothify('CPN####??')),
            'name' => fake()->words(3, true),
            'kind' => 'percent',
            'value' => 10,
        ];
    }
}
