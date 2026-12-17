<?php

namespace Database\Factories\Result;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Result\AnalyzerMessage;
use App\Models\Result\AnalyzerReviewItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AnalyzerReviewItem> */
class AnalyzerReviewItemFactory extends Factory
{
    protected $model = AnalyzerReviewItem::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->state(['company_id' => $a['company_id']]),
            'analyzer_message_id' => fn (array $a) => AnalyzerMessage::factory()->state(['company_id' => $a['company_id'], 'branch_id' => $a['branch_id']]),
            'instrument_id' => fn (array $a) => AnalyzerMessage::query()->withoutGlobalScopes()->whereKey($a['analyzer_message_id'])->value('instrument_id'),
            'analyzer_code' => 'GLU',
            'value_text' => '5.4',
            'reason' => 'unmapped_code',
        ];
    }
}
