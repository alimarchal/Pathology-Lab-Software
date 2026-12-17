<?php

namespace App\Models\Party;

use App\Models\Billing\Invoice;
use App\Models\Billing\Payment;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Lab\PriceList;
use App\Models\Order\Order;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CorporateClient extends Model
{
    use BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'corporate_clients';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'credit_limit' => 'decimal:2',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class, 'price_list_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'corporate_client_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'corporate_client_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'corporate_client_id');
    }
}
