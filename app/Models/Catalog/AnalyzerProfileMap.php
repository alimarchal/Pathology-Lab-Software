<?php

namespace App\Models\Catalog;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AnalyzerProfileMap extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'analyzer_profile_maps';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['multiplier' => 'decimal:6', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }
}
