<?php

namespace Database\Factories\Catalog;

use App\Models\Catalog\NarrativeTemplate;
use App\Models\Catalog\NarrativeTemplateSection;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<NarrativeTemplateSection> */
class NarrativeTemplateSectionFactory extends Factory
{
    protected $model = NarrativeTemplateSection::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'template_id' => fn (array $a) => NarrativeTemplate::factory()->state(['company_id' => $a['company_id']]),
            'key' => 'sec_'.fake()->unique()->numerify('#####'),
            'title' => fake()->words(2, true),
            'default_text' => 'Normal.',
            'field_type' => 'text',
        ];
    }
}
