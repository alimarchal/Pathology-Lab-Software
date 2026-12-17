<?php

namespace App\Models\Billing;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Four-eyes request (discount / waiver / refund). Decision columns are written only by ApprovalRequestService. */
class ApprovalRequest extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasUuids;

    protected $table = 'approval_requests';

    protected $guarded = ['id', 'company_id', 'status', 'decided_by', 'decided_at', 'result_id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'decided_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
