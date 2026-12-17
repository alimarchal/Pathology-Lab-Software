<?php

namespace App\Models\Catalog;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NarrativeTemplateSection extends Model
{
    use Auditable, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'narrative_template_sections';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'normal_low' => 'decimal:4',
            'normal_high' => 'decimal:4',
            'required' => 'boolean',
            'sort_order' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(NarrativeTemplate::class, 'template_id');
    }
}
