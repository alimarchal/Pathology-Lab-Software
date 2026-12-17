<?php

namespace App\Models\Order;

use App\Models\Branch;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Scopes\BranchScope;
use App\Models\Scopes\TransferScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One tube travelling from its collection branch to a processing branch of the SAME company. The tube keeps its own branch, order, invoice
 * and barcode. Lifecycle columns are written only by SampleTransferService (never mass-assigned).
 */
class SampleTransfer extends Model
{
    use Auditable, BelongsToCompany, HasUuids;

    protected $table = 'sample_transfers';

    protected $guarded = ['*'];

    public const LIVE = ['requested', 'in_transit', 'received'];

    protected static function booted(): void
    {
        static::addGlobalScope(new TransferScope);
    }

    protected function casts(): array
    {
        return ['requested_at' => 'datetime', 'dispatched_at' => 'datetime', 'received_at' => 'datetime', 'rejected_at' => 'datetime', 'cancelled_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }

    public function sample(): BelongsTo
    {
        return $this->belongsTo(Sample::class, 'sample_id')->withoutGlobalScopes([BranchScope::class]);
    }

    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id');
    }

    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
