<?php

namespace App\Models\Catalog;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Lab\Department;
use App\Models\Result\NarrativeResult;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class NarrativeTemplate extends Model
{
    use Auditable, BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'narrative_templates';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'version' => 'integer',
            'sort_order' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function sections(): HasMany
    {
        return $this->hasMany(NarrativeTemplateSection::class, 'template_id')->orderBy('sort_order');
    }

    public function tests(): HasMany
    {
        return $this->hasMany(Test::class, 'narrative_template_id');
    }

    public function narrativeResults(): HasMany
    {
        return $this->hasMany(NarrativeResult::class, 'narrative_template_id');
    }
}
