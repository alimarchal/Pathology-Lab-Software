<?php

namespace App\Models\Party;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class PatientPortalAccount extends Model
{
    use Auditable, BelongsToCompany, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'patient_portal_accounts';

    protected $guarded = ['id', 'company_id'];

    /** The temporary password is encrypted (app key) and never serialised; session_hash is a digest of a random per-login token. */
    protected $hidden = ['temp_password_enc', 'session_hash'];

    protected function casts(): array
    {
        return [
            'must_change_password' => 'boolean',
            'temp_password_enc' => 'encrypted',
            'locked_until' => 'datetime',
            'session_started_at' => 'datetime',
            'session_seen_at' => 'datetime',
            'temp_password_expires_at' => 'datetime',
            'last_login_at' => 'datetime',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'patient_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
