<?php

namespace App\Models\Party;

use App\Models\Billing\CommissionPayout;
use App\Models\Billing\ReferrerCommission;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Lab\PriceList;
use App\Models\Order\Order;
use Database\Factories\Party\ReferrerFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Referrer extends Model
{
    /** @use HasFactory<ReferrerFactory> */
    use Auditable, BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'referrers';

    protected $guarded = ['id', 'company_id'];

    /** PHI/PII: the audit log records that these changed, never the values. */
    protected array $auditMask = ['phone', 'email', 'address'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function defaultPriceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class, 'default_price_list_id');
    }

    public function referrerCommissionRules(): HasMany
    {
        return $this->hasMany(ReferrerCommissionRule::class, 'referrer_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'referrer_id');
    }

    public function referrerCommissions(): HasMany
    {
        return $this->hasMany(ReferrerCommission::class, 'referrer_id');
    }

    public function commissionPayouts(): HasMany
    {
        return $this->hasMany(CommissionPayout::class, 'referrer_id');
    }
}
