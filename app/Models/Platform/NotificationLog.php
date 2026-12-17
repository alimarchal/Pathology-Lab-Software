<?php

namespace App\Models\Platform;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Result\ReportDelivery;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

class NotificationLog extends Model
{
    use BelongsToBranch, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'notification_logs';

    protected $guarded = ['id', 'company_id'];

    public bool $branchOptional = true;

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** PHI: only a short excerpt of the message is stored (column is varchar(500)). */
    public function setBodyAttribute(?string $value): void
    {
        $this->attributes['body'] = $value === null ? null : Str::limit($value, 200, '...');
    }

    public function reportDeliveries(): HasMany
    {
        return $this->hasMany(ReportDelivery::class, 'notification_log_id');
    }

    public function notifiable(): MorphTo
    {
        return $this->morphTo();
    }
}
