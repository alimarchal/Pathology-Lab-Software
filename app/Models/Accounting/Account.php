<?php

namespace App\Models\Accounting;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One node of the company's chart of accounts (package: ChartOfAccount). */
class Account extends Model
{
    use Auditable, BelongsToCompany, HasUuids;

    protected $table = 'accounting_chart_of_accounts';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['is_group' => 'boolean', 'is_contra' => 'boolean', 'is_active' => 'boolean', 'is_system' => 'boolean', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(AccountType::class, 'account_type_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}
