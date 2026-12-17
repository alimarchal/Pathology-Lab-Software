<?php

namespace Database\Factories\Billing;

use App\Models\Billing\Invoice;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Party\Patient;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Invoice> */
class InvoiceFactory extends Factory
{
    protected $model = Invoice::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->state(['company_id' => $a['company_id']]),
            'invoice_no' => 'INV-'.fake()->unique()->numerify('########'),
            'patient_id' => fn (array $a) => Patient::factory()->state(['company_id' => $a['company_id'], 'registered_branch_id' => $a['branch_id']]),
        ];
    }

    public function issued(float $subtotal = 1000): static
    {
        return $this->state(['status' => 'issued', 'issued_at' => now(), 'subtotal' => $subtotal]);
    }

    public function forBranch(Branch $branch): static
    {
        return $this->state(['company_id' => $branch->company_id, 'branch_id' => $branch->id]);
    }
}
