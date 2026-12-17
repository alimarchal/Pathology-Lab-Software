<?php

namespace App\Models\Inventory;

use App\Models\Catalog\TestConsumable;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Item extends Model
{
    use Auditable, BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'items';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'reorder_level' => 'decimal:3',
            'reorder_qty' => 'decimal:3',
            'track_expiry' => 'boolean',
            'standard_cost' => 'decimal:2',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function preferredSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'preferred_supplier_id');
    }

    public function testConsumables(): HasMany
    {
        return $this->hasMany(TestConsumable::class, 'item_id');
    }

    public function purchaseOrderLines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class, 'item_id');
    }

    public function stockBatches(): HasMany
    {
        return $this->hasMany(StockBatch::class, 'item_id');
    }
}
