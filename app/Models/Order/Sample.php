<?php

namespace App\Models\Order;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasAttachments;
use App\Models\Lab\Container;
use App\Models\Lab\RejectionReason;
use App\Models\Lab\SampleType;
use App\Models\Result\Result;
use App\Models\User;
use Database\Factories\Order\SampleFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

class Sample extends Model
{
    /** @use HasFactory<SampleFactory> */
    use Auditable, BelongsToBranch, BelongsToCompany, HasAttachments, HasFactory, HasUuids;

    protected $table = 'samples';

    /** Visible to the branch a live transfer sends it to (BranchScope, bench routes only). */
    public ?string $transferVisibleVia = 'sample';

    /** Workflow/approval columns are written only by the transition methods below, never by mass assignment. */
    protected $guarded = ['id', 'company_id', 'status', 'collected_at', 'collected_by', 'received_at', 'received_by', 'rejected_at', 'rejection_reason_id'];

    protected function casts(): array
    {
        return [
            'volume_ml' => 'decimal:2',
            'collected_at' => 'datetime',
            'received_at' => 'datetime',
            'rejected_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function collectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    public function container(): BelongsTo
    {
        return $this->belongsTo(Container::class, 'container_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function rejectionReason(): BelongsTo
    {
        return $this->belongsTo(RejectionReason::class, 'rejection_reason_id');
    }

    public function sampleType(): BelongsTo
    {
        return $this->belongsTo(SampleType::class, 'sample_type_id');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function sampleOrderItems(): HasMany
    {
        return $this->hasMany(SampleOrderItem::class, 'sample_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(Result::class, 'sample_id');
    }

    public function markCollected(User $by): static
    {
        $this->assertStatus(['pending'], 'collect');
        $this->forceFill(['status' => 'collected', 'collected_at' => now(), 'collected_by' => $by->getKey()])->save();

        return $this;
    }

    public function markReceived(User $by): static
    {
        $this->assertStatus(['collected'], 'receive');
        $this->forceFill(['status' => 'received', 'received_at' => now(), 'received_by' => $by->getKey()])->save();

        return $this;
    }

    public function reject(RejectionReason $reason, ?string $note = null): static
    {
        $this->assertStatus(['pending', 'collected', 'received'], 'reject');
        $this->forceFill(['status' => 'rejected', 'rejected_at' => now(), 'rejection_reason_id' => $reason->getKey(), 'rejection_note' => $note])->save();

        return $this;
    }

    /** @param  list<string>  $allowed */
    private function assertStatus(array $allowed, string $action): void
    {
        if (! in_array($this->status, $allowed, true)) {
            throw new InvalidArgumentException("Cannot {$action} a sample that is {$this->status}.");
        }
    }
}
