<?php

namespace Database\Factories\Billing;

use App\Models\Billing\Invoice;
use App\Models\Billing\Payment;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Payment> */
class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->state(['company_id' => $a['company_id']]),
            'receipt_no' => 'RCT-'.fake()->unique()->numerify('########'),
            'invoice_id' => fn (array $a) => Invoice::factory()->issued(1000)->state(['company_id' => $a['company_id'], 'branch_id' => $a['branch_id']]),
            'method' => 'card',
            'amount' => 500,
            'received_by' => fn (array $a) => User::factory()->forCompany(Company::withoutGlobalScopes()->find($a['company_id'])),
        ];
    }
}
