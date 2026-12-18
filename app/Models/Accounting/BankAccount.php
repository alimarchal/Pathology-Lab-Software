<?php

namespace App\Models\Accounting;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankAccount extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasUuids;

    protected $table = 'accounting_bank_accounts';

    protected $guarded = ['id', 'company_id'];

    /** A bank account may belong to the whole company (branch_id NULL). */
    public bool $branchOptional = true;

    protected array $auditMask = ['account_no', 'iban'];

    protected function casts(): array
    {
        return ['account_no' => 'encrypted', 'iban' => 'encrypted', 'is_default' => 'boolean', 'is_active' => 'boolean', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }
}
