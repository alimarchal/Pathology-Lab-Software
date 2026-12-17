<?php

namespace App\Models\Stats;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DailyBranchStat extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'daily_branch_stats';

    protected $guarded = ['id', 'company_id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'stat_date' => 'date',
            'gross_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'collected_amount' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'refreshed_at' => 'datetime',
        ];
    }
}
