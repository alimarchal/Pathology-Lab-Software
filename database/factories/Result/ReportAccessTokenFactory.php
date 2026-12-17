<?php

namespace Database\Factories\Result;

use App\Models\Company;
use App\Models\Result\Report;
use App\Models\Result\ReportAccessToken;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ReportAccessToken> */
class ReportAccessTokenFactory extends Factory
{
    protected $model = ReportAccessToken::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'report_id' => fn (array $a) => Report::factory()->state(['company_id' => $a['company_id']]),
            'token_hash' => fn () => hash('sha256', fake()->unique()->uuid()),
            'expires_at' => now()->addDays(30),
        ];
    }
}
