<?php

namespace App\Models\Catalog;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Lab\PriceListItem;
use App\Models\Order\OrderItem;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Package extends Model
{
    use BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'packages';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function priceListItems(): HasMany
    {
        return $this->hasMany(PriceListItem::class, 'package_id');
    }

    public function packageItems(): HasMany
    {
        return $this->hasMany(PackageItem::class, 'package_id');
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'package_id');
    }
}
