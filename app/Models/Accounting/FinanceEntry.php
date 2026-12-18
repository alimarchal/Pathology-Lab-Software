<?php

namespace App\Models\Accounting;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasAttachments;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One thing a non-accountant recorded on the Money in / Money out screen. The books are posted from it; see FinanceService. */
class FinanceEntry extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasAttachments, HasUuids;

    protected $table = 'finance_entries';

    /** Everything that decides money or status is written by FinanceService only. */
    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2', 'entry_date' => 'date:Y-m-d', 'approved_at' => 'datetime', 'reversed_at' => 'datetime',
            'created_at' => 'datetime', 'updated_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
