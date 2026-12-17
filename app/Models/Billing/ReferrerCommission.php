<?php

namespace App\Models\Billing;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Party\Referrer;
use App\Models\Party\ReferrerCommissionRule;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReferrerCommission extends Model
{
    use Auditable, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'referrer_commissions';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'basis_amount' => 'decimal:2',
            'rate' => 'decimal:4',
            'commission_amount' => 'decimal:2',
            'accrued_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function invoiceItem(): BelongsTo
    {
        return $this->belongsTo(InvoiceItem::class, 'invoice_item_id');
    }

    public function payout(): BelongsTo
    {
        return $this->belongsTo(CommissionPayout::class, 'payout_id');
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(Referrer::class, 'referrer_id');
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(ReferrerCommissionRule::class, 'rule_id');
    }
}
