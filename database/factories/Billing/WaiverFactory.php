<?php

namespace Database\Factories\Billing;

use App\Models\Billing\Invoice;
use App\Models\Billing\Waiver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Waiver> */
class WaiverFactory extends Factory
{
    protected $model = Waiver::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->state(['company_id' => $a['company_id']]),
            'invoice_id' => fn (array $a) => Invoice::factory()->issued()->state(['company_id' => $a['company_id'], 'branch_id' => $a['branch_id']]),
            'category' => 'pathologist',
            'amount' => 500,
            'reason' => 'Free of charge on the pathologist\'s instruction',
            'requested_by' => fn (array $a) => User::factory()->state(['company_id' => $a['company_id']]),
            'approved_by' => fn (array $a) => User::factory()->state(['company_id' => $a['company_id']]),
        ];
    }
}
