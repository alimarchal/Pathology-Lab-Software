<?php

namespace App\Models\Insurance;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderCoverage extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasUuids;

    protected $table = 'order_coverages';

    protected $guarded = ['id', 'company_id', 'status'];

    protected function casts(): array
    {
        return [
            'service_date' => 'date',
            'billed_total' => 'decimal:2',
            'copay_total' => 'decimal:2',
            'over_limit_amount' => 'decimal:2',
            'insurer_share' => 'decimal:2',
            'patient_share' => 'decimal:2',
            'copay_value' => 'decimal:2',
            'cancelled_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderCoverageLine::class, 'order_coverage_id');
    }

    public function coverage(): BelongsTo
    {
        return $this->belongsTo(PatientCoverage::class, 'patient_coverage_id');
    }
}
