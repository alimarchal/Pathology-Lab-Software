<?php

namespace App\Models\Insurance;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class InsurancePlan extends Model
{
    use Auditable, BelongsToCompany, HasUuids, SoftDeletes;

    protected $table = 'insurance_plans';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'copay_value' => 'decimal:2',
            'annual_limit' => 'decimal:2',
            'per_visit_limit' => 'decimal:2',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function panel(): BelongsTo
    {
        return $this->belongsTo(InsurerPanel::class, 'panel_id');
    }
}
