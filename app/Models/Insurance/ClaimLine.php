<?php

namespace App\Models\Insurance;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ClaimLine extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'claim_lines';

    public $timestamps = false;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'billed_amount' => 'decimal:2',
            'approved_amount' => 'decimal:2',
            'rejected_amount' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }
}
