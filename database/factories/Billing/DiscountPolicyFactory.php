<?php

namespace Database\Factories\Billing;

use App\Models\Billing\DiscountPolicy;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DiscountPolicy> */
class DiscountPolicyFactory extends Factory
{
    protected $model = DiscountPolicy::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'scope_type' => 'role',
            'scope_name' => 'Receptionist',
            'max_percent' => 10,
        ];
    }
}
