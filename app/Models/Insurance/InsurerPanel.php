<?php

namespace App\Models\Insurance;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class InsurerPanel extends Model
{
    use Auditable, BelongsToCompany, HasUuids, SoftDeletes;

    protected $table = 'insurer_panels';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'effective_to' => 'date',
            'discount_percent' => 'decimal:2',
            'copay_value' => 'decimal:2',
            'copay_cap' => 'decimal:2',
            'preauth_threshold' => 'decimal:2',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class, 'insurer_id');
    }

    public function plans(): HasMany
    {
        return $this->hasMany(InsurancePlan::class, 'panel_id');
    }

    public function rules(): HasMany
    {
        return $this->hasMany(PanelTestRule::class, 'panel_id');
    }
}
