<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Platform\DatabaseNotification;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

/**
 * Global table (login by e-mail), so it carries NO tenant global scope: the auth provider must be able to
 * find the user before any tenant is known. Always query it through $company->users() or scopeForCompany().
 * company_id is NULL only for platform super-admins.
 */
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use Auditable, HasFactory, HasRoles, HasUuids, Notifiable, SoftDeletes;

    protected $guarded = ['id', 'company_id', 'is_active', 'account_type'];

    /** PHI/PII: the audit log records that these changed, never the values. */
    protected array $auditMask = ['phone'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function defaultBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'default_branch_id');
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'branch_user')->withPivot('company_id');
    }

    public function scopeForCompany($query, string $companyId)
    {
        return $query->where($this->qualifyColumn('company_id'), $companyId);
    }

    /** Stored (database-channel) notifications: our tenant-aware model, newest first. */
    public function notifications(): MorphMany
    {
        return $this->morphMany(DatabaseNotification::class, 'notifiable')->latest();
    }

    public function isPortalUser(): bool
    {
        return $this->account_type === 'patient';
    }

    public function isPlatformAdmin(): bool
    {
        return $this->company_id === null;
    }

    /** Give the user access to branches of their own company (composite FK rejects any other company). */
    public function grantBranches(array $branchIds): void
    {
        $this->branches()->syncWithoutDetaching(
            collect($branchIds)->mapWithKeys(fn ($id) => [$id => ['company_id' => $this->company_id]])->all()
        );
    }
}
