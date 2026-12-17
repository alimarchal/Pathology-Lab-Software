<?php

namespace App\Models\Billing;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Discount extends Model
{
    use Auditable, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'discounts';

    protected $guarded = ['id', 'company_id'];

    public const SOURCES = ['manual', 'coupon', 'waiver'];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'value' => 'decimal:4',
            'amount' => 'decimal:2',
            'approved_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    public function invoiceItem(): BelongsTo
    {
        return $this->belongsTo(InvoiceItem::class, 'invoice_item_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class, 'coupon_id');
    }

    public function waiver(): BelongsTo
    {
        return $this->belongsTo(Waiver::class, 'waiver_id');
    }
}
