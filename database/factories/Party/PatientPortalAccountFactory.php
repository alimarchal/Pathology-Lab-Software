<?php

namespace Database\Factories\Party;

use App\Models\Company;
use App\Models\Party\Patient;
use App\Models\Party\PatientPortalAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientPortalAccount> */
class PatientPortalAccountFactory extends Factory
{
    protected $model = PatientPortalAccount::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'patient_id' => fn (array $a) => Patient::factory()->state(['company_id' => $a['company_id']]),
            'user_id' => fn (array $a) => User::factory()->state(['company_id' => $a['company_id']]),
            'temp_password_expires_at' => now()->addDay(),
        ];
    }
}
