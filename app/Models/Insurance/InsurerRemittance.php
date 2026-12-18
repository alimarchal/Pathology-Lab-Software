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

class InsurerRemittance extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasAttachments, HasUuids;

    protected $table = 'insurer_remittances';

    protected $guarded = ['id', 'company_id', 'status', 'allocated_amount', 'unapplied_amount', 'voided_at', 'voided_by'];

    protected function casts(): array
    {
        return [
            'received_on' => 'date',
            'amount' => 'decimal:2',
            'allocated_amount' => 'decimal:2',
            'unapplied_amount' => 'decimal:2',
            'voided_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(RemittanceAllocation::class, 'remittance_id');
    }

    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class, 'insurer_id');
    }
}
