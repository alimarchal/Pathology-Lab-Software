<?php

namespace Database\Factories\Result;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\Instrument;
use App\Models\Result\AnalyzerMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AnalyzerMessage> */
class AnalyzerMessageFactory extends Factory
{
    protected $model = AnalyzerMessage::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->state(['company_id' => $a['company_id']]),
            'instrument_id' => fn (array $a) => Instrument::factory()->state(['company_id' => $a['company_id'], 'branch_id' => $a['branch_id']]),
            'protocol' => 'astm',
            'payload' => 'H|\\^&|||ANALYZER|||||||P|1\rP|1||PAT1\rO|1|S123||^^^GLU\rR|1|^^^GLU|5.4|mmol/L\rL|1|N',
            'payload_sha256' => fn () => hash('sha256', fake()->unique()->uuid()),
        ];
    }
}
