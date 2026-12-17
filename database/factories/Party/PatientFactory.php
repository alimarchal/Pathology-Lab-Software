<?php

namespace Database\Factories\Party;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Party\Patient;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Patient> */
class PatientFactory extends Factory
{
    protected $model = Patient::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'registered_branch_id' => fn (array $a) => Branch::factory()->state(['company_id' => $a['company_id']]),
            'mrn' => 'MRN-'.fake()->unique()->numerify('#######'),
            'name' => fake()->name(),
            'sex' => fake()->randomElement(['male', 'female']),
            'dob' => fake()->dateTimeBetween('-80 years', '-1 year')->format('Y-m-d'),
            'phone' => fake()->numerify('03#########'),
        ];
    }

    public function forBranch(Branch $branch): static
    {
        return $this->state(['company_id' => $branch->company_id, 'registered_branch_id' => $branch->id]);
    }
}
