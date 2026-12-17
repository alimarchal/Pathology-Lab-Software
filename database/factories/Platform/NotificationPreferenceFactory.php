<?php

namespace Database\Factories\Platform;

use App\Models\Company;
use App\Models\Platform\NotificationPreference;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<NotificationPreference> */
class NotificationPreferenceFactory extends Factory
{
    protected $model = NotificationPreference::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'user_id' => fn (array $a) => User::factory()->state(['company_id' => $a['company_id']]),
            'event' => 'critical_result',
            'channel' => 'email',
        ];
    }
}
