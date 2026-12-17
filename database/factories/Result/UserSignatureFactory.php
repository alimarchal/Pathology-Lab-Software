<?php

namespace Database\Factories\Result;

use App\Models\Company;
use App\Models\Result\UserSignature;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<UserSignature> */
class UserSignatureFactory extends Factory
{
    protected $model = UserSignature::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'user_id' => fn (array $a) => User::factory()->state(['company_id' => $a['company_id']]),
            'display_name' => 'Dr. '.fake()->name(),
            'qualification' => 'MBBS, FCPS (Chemical Pathology)',
            'registration_body' => 'PMDC',
            'registration_no' => fake()->numerify('#####-P'),
        ];
    }
}
