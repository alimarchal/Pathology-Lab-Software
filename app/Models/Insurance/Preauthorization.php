<?php

namespace App\Models\Insurance;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Preauthorization extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasAttachments, HasUuids;

    protected $table = 'preauthorizations';

    protected $guarded = ['id', 'company_id', 'status'];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
            'valid_until' => 'date',
            'estimated_amount' => 'decimal:2',
            'approved_amount' => 'decimal:2',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PreauthorizationItem::class, 'preauth_id');
    }

    public function coverage(): BelongsTo
    {
        return $this->belongsTo(PatientCoverage::class, 'patient_coverage_id');
    }
}
