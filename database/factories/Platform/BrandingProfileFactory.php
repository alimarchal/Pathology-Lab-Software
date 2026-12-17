<?php

namespace Database\Factories\Platform;

use App\Models\Company;
use App\Models\Platform\BrandingProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BrandingProfile> */
class BrandingProfileFactory extends Factory
{
    protected $model = BrandingProfile::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'name' => fake()->company(),
        ];
    }
}
