<?php

namespace App\Models\Accounting;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A voucher. Created as a draft, posted once (balanced, numbered, hash-chained), never edited afterwards: it is reversed.
 * Status, numbers and the hash chain are written only by JournalService (mass assignment is closed for them).
 */
class JournalEntry extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasUuids;

    protected $table = 'accounting_journal_entries';

    protected $guarded = ['id', 'company_id', 'status', 'voucher_number', 'posted_at', 'posted_by', 'chain_seq', 'previous_hash', 'entry_hash', 'reversed_by_id', 'reversed_at'];

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'posted_at' => 'datetime', 'reversed_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class, 'journal_entry_id')->orderBy('line_no');
    }

    public function voucherType(): BelongsTo
    {
        return $this->belongsTo(VoucherType::class, 'voucher_type_id');
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AccountingPeriod::class, 'accounting_period_id');
    }
}
