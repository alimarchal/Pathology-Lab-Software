<?php

namespace Database\Factories\Result;

use App\Models\Company;
use App\Models\Result\CriticalNotification;
use App\Models\Result\Result;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CriticalNotification> */
class CriticalNotificationFactory extends Factory
{
    protected $model = CriticalNotification::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'result_id' => fn (array $a) => Result::factory()->state(['company_id' => $a['company_id']]),
            'called_by' => fn (array $a) => User::factory()->state(['company_id' => $a['company_id']]),
            'called_to_name' => 'Dr. '.fake()->lastName(),
            'called_to_role' => 'physician',
            'read_back_confirmed' => true,
            'read_back_at' => now(),
        ];
    }
}
