<?php

namespace App\Models\Party;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A referring doctor's / clinic's portal login. No password is stored here: the temporary one is shown once to staff and then only exists as a hash on `users`. */
class ReferrerPortalAccount extends Model
{
    use Auditable, BelongsToCompany, HasUuids, SoftDeletes;

    protected $table = 'referrer_portal_accounts';

    protected $guarded = ['id', 'company_id'];

    protected $hidden = ['session_hash'];

    protected function casts(): array
    {
        return [
            'must_change_password' => 'boolean', 'is_active' => 'boolean', 'notify_email' => 'boolean',
            'temp_password_expires_at' => 'datetime', 'locked_until' => 'datetime', 'last_login_at' => 'datetime',
            'session_started_at' => 'datetime', 'session_seen_at' => 'datetime',
            'created_at' => 'datetime', 'updated_at' => 'datetime', 'deleted_at' => 'datetime',
        ];
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(Referrer::class, 'referrer_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
