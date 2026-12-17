<?php

namespace App\Models\Result;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Platform\NotificationLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReportDelivery extends Model
{
    use Auditable, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'report_deliveries';

    protected $guarded = ['id', 'company_id'];

    /** The real recipient (phone / e-mail) is PHI: stored encrypted, never serialised. `recipient` holds a masked form for lists. */
    protected $hidden = ['recipient_encrypted'];

    protected array $auditExclude = ['recipient_encrypted'];

    protected function casts(): array
    {
        return [
            'recipient_encrypted' => 'encrypted',
            'attempts' => 'integer',
            'delivered_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'next_retry_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function notificationLog(): BelongsTo
    {
        return $this->belongsTo(NotificationLog::class, 'notification_log_id');
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class, 'report_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
