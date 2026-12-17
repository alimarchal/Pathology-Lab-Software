<?php

namespace App\Models\Billing;

use App\Models\Catalog\Package;
use App\Models\Catalog\Test;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Party\CorporateClient;
use App\Models\Party\Referrer;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class Coupon extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'coupons';

    protected $guarded = ['id', 'company_id'];

    public bool $branchOptional = true;

    protected function casts(): array
    {
        return [
            'value' => 'decimal:4',
            'max_discount_amount' => 'decimal:2',
            'min_invoice_amount' => 'decimal:2',
            'valid_from' => 'datetime',
            'valid_to' => 'datetime',
            'is_active' => 'boolean',
            'max_redemptions' => 'integer',
            'max_per_patient' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function test(): BelongsTo
    {
        return $this->belongsTo(Test::class, 'test_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(Referrer::class, 'referrer_id');
    }

    public function corporateClient(): BelongsTo
    {
        return $this->belongsTo(CorporateClient::class, 'corporate_client_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class, 'coupon_id');
    }

    public function discounts(): HasMany
    {
        return $this->hasMany(Discount::class, 'coupon_id');
    }

    /** Date window and switch only; usage limits and who/where restrictions are checked by the redemption service. */
    public function isRedeemableAt(?\DateTimeInterface $at = null): bool
    {
        $at = Carbon::instance($at ?? now());

        return $this->is_active && $this->deleted_at === null
            && ($this->valid_from === null || $this->valid_from->lte($at))
            && ($this->valid_to === null || $this->valid_to->gte($at));
    }

    /** Net uses so far (redeem rows minus reversals), one indexed count. */
    public function timesUsed(): int
    {
        return CouponRedemption::query()->where('coupon_id', $this->getKey())->where('entry_type', 'redeem')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('coupon_redemptions as rv')->whereColumn('rv.reverses_id', 'coupon_redemptions.id'))
            ->count();
    }
}
