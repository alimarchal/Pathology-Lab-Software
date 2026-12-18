<?php

namespace App\Models\Insurance;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class RemittanceAllocation extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'remittance_allocations';

    public $timestamps = false;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'shortfall_amount' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }
}
