<?php

namespace App\Models\Result;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CriticalNotification extends Model
{
    use AppendOnly, Auditable, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'critical_notifications';

    protected $guarded = ['id', 'company_id'];

    public const UPDATED_AT = null;

    /** PHI/PII: the audit log records that these changed, never the values. */
    protected array $auditMask = ['called_to_contact', 'called_to_name'];

    protected function casts(): array
    {
        return [
            'called_at' => 'datetime',
            'read_back_confirmed' => 'boolean',
            'read_back_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(Result::class, 'result_id');
    }

    public function narrativeResult(): BelongsTo
    {
        return $this->belongsTo(NarrativeResult::class, 'narrative_result_id');
    }

    public function calledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'called_by');
    }
}
