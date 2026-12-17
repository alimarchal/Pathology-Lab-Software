<?php

namespace App\Models\Billing;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class DiscountPolicy extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'discount_policies';

    protected $guarded = ['id', 'company_id'];

    public bool $branchOptional = true;

    protected function casts(): array
    {
        return [
            'max_percent' => 'decimal:2',
            'max_amount' => 'decimal:2',
            'requires_reason' => 'boolean',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }
}
