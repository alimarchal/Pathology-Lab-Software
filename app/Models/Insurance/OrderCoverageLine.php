<?php

namespace App\Models\Insurance;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class OrderCoverageLine extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'order_coverage_lines';

    public $timestamps = false;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'standard_price' => 'decimal:2',
            'contract_price' => 'decimal:2',
            'copay_amount' => 'decimal:2',
            'insurer_amount' => 'decimal:2',
            'patient_amount' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }
}
