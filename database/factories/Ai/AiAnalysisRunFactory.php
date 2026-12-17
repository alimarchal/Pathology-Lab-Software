<?php

namespace Database\Factories\Ai;

use App\Models\Ai\AiAnalysis;
use App\Models\Ai\AiAnalysisRun;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AiAnalysisRun> */
class AiAnalysisRunFactory extends Factory
{
    protected $model = AiAnalysisRun::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'analysis_id' => fn (array $a) => AiAnalysis::factory()->state(['company_id' => $a['company_id']]),
            'provider' => 'anthropic', 'model' => 'claude-test', 'parsed_ok' => true, 'tokens_in' => 1000, 'tokens_out' => 400, 'latency_ms' => 900, 'cost_estimate' => 0.009,
        ];
    }
}
