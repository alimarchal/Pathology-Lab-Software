<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Platform\DatabaseNotification;
use App\Services\Access\EffectivePermissions;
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
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Contracts\Permission;
use Spatie\Permission\Traits\HasRoles;

/**
 * Global table (login by e-mail), so it carries NO tenant global scope: the auth provider must be able to
 * find the user before any tenant is known. Always query it through $company->users() or scopeForCompany().
 * company_id is NULL only for platform super-admins.
 */
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use Auditable, HasApiTokens, HasFactory, HasUuids, Notifiable, SoftDeletes;

    use HasRoles {
        hasPermissionTo as protected spatieHasPermissionTo;
    }

    /** Anything that changes who the user is or what they may do is assigned explicitly by the access services, never mass-assigned. */
    protected $guarded = [
        'id', 'company_id', 'is_active', 'account_type', 'must_change_password', 'password_changed_at', 'temp_password_expires_at', 'discount_limit_percent', 'cash_shift_rule',
        'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at',
    ];

    /** PHI/PII: the audit log records that these changed, never the values. */
    protected array $auditMask = ['phone'];

    /** Secrets never reach the audit log, even masked. */
    protected array $auditExclude = ['two_factor_secret', 'two_factor_recovery_codes'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
            'must_change_password' => 'boolean',
            'password_changed_at' => 'datetime',
            'temp_password_expires_at' => 'datetime',
            'discount_limit_percent' => 'decimal:2',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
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

    /** A referring-doctor portal login: sees only the orders that name its referrer (ReferrerScope behaviour inside PortalPatientScope). */
    public function isReferrerUser(): bool
    {
        return $this->account_type === 'referrer';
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

    /**
     * Single enforcement point for the per-user DENY list and the company plan (disabled modules): Spatie's Gate callback, the
     * `permission:` middleware, can() and direct calls all end up here, so a denied permission can never slip through.
     */
    public function hasPermissionTo($permission, ?string $guardName = null): bool
    {
        $name = $permission instanceof Permission ? $permission->name : (is_string($permission) ? $permission : null);

        if ($name !== null && app(EffectivePermissions::class)->isBlocked($this, $name)) {
            return false;
        }

        if ($this->spatieHasPermissionTo($permission, $guardName)) {
            return true;
        }

        // "whoever verifies may also approve" (company setting): results.approve then comes with results.verify
        $source = $name === null ? null : app(EffectivePermissions::class)->delegatedFrom($this, $name);

        return $source !== null && $this->spatieHasPermissionTo($source, $guardName);
    }

    /**
     * Holds results.approve in their own right (role or direct grant), not through "whoever verifies may also approve". Clinical decisions about the
     * catalog (signing off reference ranges) need this: that setting is about releasing results only.
     */
    public function isPathologistApprover(): bool
    {
        return $this->can('results.approve') && ($this->company_id === null || in_array('results.approve', app(EffectivePermissions::class)->names($this, delegated: false), true));
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null;
    }
}
