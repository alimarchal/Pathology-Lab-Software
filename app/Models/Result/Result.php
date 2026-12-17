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
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Result extends Model
{
    use Auditable, BelongsToCompany, HasFactory;

    protected $table = 'results';

    protected $guarded = ['id', 'is_critical', 'company_id'];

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
}
