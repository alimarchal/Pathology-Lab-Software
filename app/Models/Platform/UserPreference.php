<?php

namespace App\Models\Platform;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One row per user: whitelisted personal settings (see App\Services\Account\UserPreferences). */
class UserPreference extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'user_preferences';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['data' => 'array', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }
}
