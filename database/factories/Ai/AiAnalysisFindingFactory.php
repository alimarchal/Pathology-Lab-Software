<?php

namespace Database\Factories\Ai;

use App\Models\Ai\AiAnalysis;
use App\Models\Ai\AiAnalysisFinding;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AiAnalysisFinding> */
class AiAnalysisFindingFactory extends Factory
{
    protected $model = AiAnalysisFinding::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'analysis_id' => fn (array $a) => AiAnalysis::factory()->state(['company_id' => $a['company_id']]),
            'parameter_code' => 'HB', 'finding_key' => 'HB|low', 'direction' => 'low', 'cluster' => 'microcytic_anaemia',
            'finding_text' => 'Hemoglobin is low.', 'confidence' => 0.7, 'confidence_label' => 'medium',
        ];
    }
}
