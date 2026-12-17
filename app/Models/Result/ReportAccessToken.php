<?php

namespace App\Models\Result;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReportAccessToken extends Model
{
    use Auditable, BelongsToCompany, HasFactory, HasUuids;

    protected $table = 'report_access_tokens';

    protected $guarded = ['id', 'company_id', 'token_hash', 'pin_hash', 'failed_attempts', 'locked_until', 'access_count', 'last_accessed_at', 'last_ip', 'revoked_at', 'revoked_by'];

    /** Kept out of the audit log entirely (secrets / bulky PHI payloads). */
    protected array $auditExclude = ['token_hash', 'pin_hash'];

    protected $hidden = ['token_hash', 'pin_hash'];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'expires_at' => 'datetime',
            'require_dob' => 'boolean',
            'locked_until' => 'datetime',
            'last_accessed_at' => 'datetime',
            'revoked_at' => 'datetime',
            'failed_attempts' => 'integer',
            'access_count' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class, 'report_id');
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(ReportDelivery::class, 'delivery_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }
}
