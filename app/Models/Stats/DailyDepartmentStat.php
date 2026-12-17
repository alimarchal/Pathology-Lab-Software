<?php

namespace App\Models\Stats;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Lab\Department;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyDepartmentStat extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'daily_department_stats';

    protected $guarded = ['id', 'company_id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'stat_date' => 'date',
            'avg_tat_minutes' => 'decimal:1',
            'revenue' => 'decimal:2',
            'refreshed_at' => 'datetime',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }
}
