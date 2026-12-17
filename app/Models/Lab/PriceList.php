<?php

namespace App\Models\Lab;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Order\Order;
use App\Models\Party\CollectionCentre;
use App\Models\Party\CorporateClient;
use App\Models\Party\Referrer;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PriceList extends Model
{
    use Auditable, BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'price_lists';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'valid_from' => 'date',
            'valid_to' => 'date',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function priceListItems(): HasMany
    {
        return $this->hasMany(PriceListItem::class, 'price_list_id');
    }

    public function referrers(): HasMany
    {
        return $this->hasMany(Referrer::class, 'default_price_list_id');
    }

    public function collectionCentres(): HasMany
    {
        return $this->hasMany(CollectionCentre::class, 'price_list_id');
    }

    public function corporateClients(): HasMany
    {
        return $this->hasMany(CorporateClient::class, 'price_list_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'price_list_id');
    }
}
