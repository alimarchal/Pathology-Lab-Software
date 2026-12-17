<?php

namespace Database\Factories\Catalog;

use App\Models\Catalog\NarrativeTemplate;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<NarrativeTemplate> */
class NarrativeTemplateFactory extends Factory
{
    protected $model = NarrativeTemplate::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'NT'.fake()->unique()->numerify('#####'),
            'name' => fake()->unique()->words(3, true),
            'modality' => 'ultrasound',
        ];
    }
}
