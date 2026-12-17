<?php

namespace Database\Factories\Ai;

use App\Models\Ai\AiAnalysis;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Order\Order;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AiAnalysis> */
class AiAnalysisFactory extends Factory
{
    protected $model = AiAnalysis::class;

    public function definition(): array
    {
        $hash = hash('sha256', fake()->unique()->uuid());

        return [
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->state(['company_id' => $a['company_id']]),
            'order_id' => fn (array $a) => Order::factory()->state(['company_id' => $a['company_id'], 'branch_id' => $a['branch_id']]),
            'status' => 'queued',
            'prompt_version' => 'analysis.v1',
            'schema_version' => 1,
            'payload_hash' => $hash,
            'input_hash' => hash('sha256', $hash.'in'),
            'consent_snapshot' => ['accepted_by' => null, 'accepted_at' => now()->toIso8601String(), 'terms_version' => config('ai.terms_version')],
            'providers' => [],
        ];
    }

    public function done(): static
    {
        return $this->state(fn () => [
            'status' => 'done', 'summary_en' => 'Mild anaemia pattern.', 'summary_ur' => 'ہلکے خون کی کمی کا پیٹرن (anaemia)۔', 'urdu_status' => 'ok', 'urgency' => 'routine',
            'confidence_score' => 0.72, 'confidence_label' => 'medium', 'confidence_breakdown' => [], 'finished_at' => now(),
        ]);
    }
}
