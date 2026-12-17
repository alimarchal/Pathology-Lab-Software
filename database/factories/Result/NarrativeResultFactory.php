<?php

namespace Database\Factories\Result;

use App\Models\Company;
use App\Models\Order\OrderItem;
use App\Models\Result\NarrativeResult;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<NarrativeResult> */
class NarrativeResultFactory extends Factory
{
    protected $model = NarrativeResult::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'order_item_id' => fn (array $a) => OrderItem::factory()->state(['company_id' => $a['company_id']]),
            'sections' => [['key' => 'liver', 'title' => 'Liver', 'field_type' => 'text', 'value' => 'Normal size and echotexture.']],
            'impression' => 'Normal study.',
        ];
    }
}
