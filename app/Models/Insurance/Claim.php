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

class Claim extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasAttachments, HasUuids;

    protected $table = 'claims';

    protected $guarded = ['id', 'company_id', 'status', 'approved_amount', 'rejected_amount', 'paid_amount', 'written_off_amount', 'outstanding', 'submitted_at', 'closed_at', 'cancelled_at', 'ready_at'];

    protected function casts(): array
    {
        return [
            'service_date' => 'date',
            'submit_by' => 'date',
            'billed_amount' => 'decimal:2',
            'approved_amount' => 'decimal:2',
            'rejected_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'written_off_amount' => 'decimal:2',
            'outstanding' => 'decimal:2',
            'ready_at' => 'datetime',
            'submitted_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ClaimLine::class, 'claim_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ClaimEvent::class, 'claim_id');
    }

    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class, 'insurer_id');
    }
}
