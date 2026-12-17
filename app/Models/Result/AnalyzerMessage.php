<?php

namespace App\Models\Result;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Inventory\Instrument;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AnalyzerMessage extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'analyzer_messages';

    protected $guarded = ['id', 'company_id'];

    /** Kept out of the audit log entirely (secrets / bulky PHI payloads). */
    protected array $auditExclude = ['payload'];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
            'results_created' => 'integer',
            'results_queued' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class, 'instrument_id');
    }

    public function reviewItems(): HasMany
    {
        return $this->hasMany(AnalyzerReviewItem::class, 'analyzer_message_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(Result::class, 'analyzer_message_id');
    }
}
