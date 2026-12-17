<?php

namespace Database\Factories\Billing;

use App\Models\Billing\Coupon;
use App\Models\Billing\CouponRedemption;
use App\Models\Billing\Invoice;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CouponRedemption> */
class CouponRedemptionFactory extends Factory
{
    protected $model = CouponRedemption::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->state(['company_id' => $a['company_id']]),
            'coupon_id' => fn (array $a) => Coupon::factory()->state(['company_id' => $a['company_id']]),
            'invoice_id' => fn (array $a) => Invoice::factory()->state(['company_id' => $a['company_id'], 'branch_id' => $a['branch_id']]),
            'redeemed_by' => fn (array $a) => User::factory()->state(['company_id' => $a['company_id']]),
            'amount' => 100,
        ];
    }
}
