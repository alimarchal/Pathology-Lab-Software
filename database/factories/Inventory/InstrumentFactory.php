<?php

namespace Database\Factories\Inventory;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\Instrument;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Instrument> */
class InstrumentFactory extends Factory
{
    protected $model = Instrument::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => fn (array $a) => Branch::factory()->state(['company_id' => $a['company_id']]),
            'code' => 'INS'.fake()->unique()->numerify('#####'),
            'name' => fake()->words(2, true),
            'interface_type' => 'astm',
        ];
    }
}
