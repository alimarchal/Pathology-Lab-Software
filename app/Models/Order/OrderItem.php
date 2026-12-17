<?php

namespace App\Models\Order;

use App\Models\Billing\InvoiceItem;
use App\Models\Catalog\Package;
use App\Models\Catalog\Test;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Result\Result;
use Database\Factories\Order\OrderItemFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderItem extends Model
{
    /** @use HasFactory<OrderItemFactory> */
    use Auditable, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'order_items';

    protected $guarded = ['id', 'net_price', 'company_id'];

    protected function casts(): array
    {
        return [
            'list_price' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'net_price' => 'decimal:2',
            'tat_due_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }

    public function parentItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'parent_item_id');
    }

    public function test(): BelongsTo
    {
        return $this->belongsTo(Test::class, 'test_id');
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'parent_item_id');
    }

    public function sampleOrderItems(): HasMany
    {
        return $this->hasMany(SampleOrderItem::class, 'order_item_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(Result::class, 'order_item_id');
    }

    public function invoiceItems(): HasMany
    {
        return $this->hasMany(InvoiceItem::class, 'order_item_id');
    }
}
