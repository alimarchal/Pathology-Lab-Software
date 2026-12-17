<?php

namespace App\Models\Catalog;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Editable starting point for an analyzer FAMILY (generic code map). Not a certified driver: always verified against the real interface spec. */
class AnalyzerProfile extends Model
{
    use Auditable, BelongsToCompany, HasUuids, SoftDeletes;

    protected $table = 'analyzer_profiles';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['is_system' => 'boolean', 'is_active' => 'boolean', 'created_at' => 'datetime', 'updated_at' => 'datetime', 'deleted_at' => 'datetime'];
    }

    public function maps(): HasMany
    {
        return $this->hasMany(AnalyzerProfileMap::class, 'profile_id')->orderBy('sort_order');
    }
}
