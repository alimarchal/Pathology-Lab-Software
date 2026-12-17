<?php

namespace Database\Factories\Result;

use App\Models\Company;
use App\Models\Order\Order;
use App\Models\Result\Report;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Report> */
class ReportFactory extends Factory
{
    protected $model = Report::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'order_id' => fn (array $a) => Order::factory()->state(['company_id' => $a['company_id']]),
        ];
    }

    /** A released report needs a signer and a stored PDF (DB CHECK). */
    public function final(User $signer): static
    {
        return $this->state(['status' => 'final', 'pdf_disk' => 'phi', 'pdf_path' => 'reports/'.fake()->uuid().'.pdf', 'signed_by' => $signer->id, 'signed_at' => now()]);
    }
}
