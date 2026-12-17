<?php

namespace App\Models\Accounting;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lines are written in bulk by JournalService and audited through their entry (posted event carries the totals). */
class JournalEntryLine extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'accounting_journal_entry_lines';

    public $timestamps = false;

    protected $guarded = ['id', 'company_id', 'entry_date', 'is_posted'];

    protected function casts(): array
    {
        return ['debit' => 'decimal:2', 'credit' => 'decimal:2', 'entry_date' => 'date:Y-m-d', 'is_posted' => 'boolean'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}
