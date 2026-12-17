<?php

namespace App\Models\Result;

use App\Models\Catalog\ReferenceRange;
use App\Models\Catalog\TestParameter;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Inventory\Instrument;
use App\Models\Order\OrderItem;
use App\Models\Order\Sample;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

class Result extends Model
{
    use Auditable, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'results';

    /** Workflow/approval columns are written only by the transition methods below, never by mass assignment. */
    protected $guarded = ['id', 'company_id', 'is_critical', 'status', 'entered_by', 'entered_at', 'verified_by', 'verified_at', 'approved_by', 'approved_at', 'critical_notified_by', 'critical_notified_at'];

    protected function casts(): array
    {
        return [
            'value_numeric' => 'decimal:6',
            'is_critical' => 'boolean',
            'ref_low' => 'decimal:6',
            'ref_high' => 'decimal:6',
            'ref_critical_low' => 'decimal:6',
            'ref_critical_high' => 'decimal:6',
            'entered_at' => 'datetime',
            'verified_at' => 'datetime',
            'approved_at' => 'datetime',
            'critical_notified_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class, 'instrument_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    public function parameter(): BelongsTo
    {
        return $this->belongsTo(TestParameter::class, 'parameter_id');
    }

    public function referenceRange(): BelongsTo
    {
        return $this->belongsTo(ReferenceRange::class, 'reference_range_id');
    }

    public function sample(): BelongsTo
    {
        return $this->belongsTo(Sample::class, 'sample_id');
    }

    public function criticalNotifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'critical_notified_by');
    }

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function resultAmendments(): HasMany
    {
        return $this->hasMany(ResultAmendment::class, 'result_id');
    }

    /** pending -> entered (value must be present; DB CHECK also enforces it). */
    public function markEntered(User $by): static
    {
        return $this->advance('pending', 'entered', 'entered', $by);
    }

    public function markVerified(User $by): static
    {
        return $this->advance('entered', 'verified', 'verified', $by);
    }

    public function markApproved(User $by): static
    {
        return $this->advance('verified', 'approved', 'approved', $by);
    }

    public function markCriticalNotified(User $by, string $notifiedTo): static
    {
        $this->forceFill(['critical_notified_by' => $by->getKey(), 'critical_notified_to' => $notifiedTo, 'critical_notified_at' => now()])->save();

        return $this;
    }

    private function advance(string $from, string $to, string $prefix, User $by): static
    {
        if ($this->status !== $from) {
            throw new InvalidArgumentException("Result is {$this->status}, expected {$from} before {$to}.");
        }

        $this->forceFill(['status' => $to, "{$prefix}_by" => $by->getKey(), "{$prefix}_at" => now()])->save();

        return $this;
    }
}
