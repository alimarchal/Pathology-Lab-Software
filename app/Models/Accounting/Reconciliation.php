<?php

namespace App\Models\Accounting;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Reconciliation extends Model
{
    use Auditable, BelongsToCompany, HasUuids;

    protected $table = 'accounting_reconciliations';

    protected $guarded = ['id', 'company_id', 'status', 'completed_at', 'completed_by', 'created_by'];

    protected function casts(): array
    {
        return ['statement_date' => 'date:Y-m-d', 'statement_balance' => 'decimal:2', 'book_balance' => 'decimal:2', 'completed_at' => 'datetime'];
    }
}
