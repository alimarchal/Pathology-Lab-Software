<?php

namespace App\Models\Insurance;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PatientCoverage extends Model
{
    use Auditable, BelongsToCompany, HasAttachments, HasUuids;

    protected $table = 'patient_coverages';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'valid_from' => 'date',
            'valid_to' => 'date',
            'copay_value' => 'decimal:2',
            'annual_limit' => 'decimal:2',
            'is_primary' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(InsurancePolicy::class, 'policy_id');
    }

    public function verifications(): HasMany
    {
        return $this->hasMany(CoverageVerification::class, 'patient_coverage_id');
    }
}
