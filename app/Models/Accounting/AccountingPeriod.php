<?php

namespace App\Models\Accounting;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AccountingPeriod extends Model
{
    use Auditable, BelongsToCompany, HasUuids;

    protected $table = 'accounting_periods';

    protected $guarded = ['id', 'company_id', 'status', 'closed_at', 'closed_by', 'locked_at', 'locked_by'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'closed_at' => 'datetime', 'locked_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }
}
