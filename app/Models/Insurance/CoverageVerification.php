<?php

namespace App\Models\Insurance;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CoverageVerification extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasUuids;

    protected $table = 'coverage_verifications';

    public $timestamps = false;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
            'reported_limit_remaining' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function coverage(): BelongsTo
    {
        return $this->belongsTo(PatientCoverage::class, 'patient_coverage_id');
    }
}
