<?php

namespace App\Services\Platform;

use App\Models\Company;
use App\Services\AuditLogger;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Suspend / reactivate a company. Suspension only flips companies.is_active and records when and why: users, branches, orders and every other row
 * stay exactly as they were, so reactivation restores full access. Both directions are audited.
 */
class CompanyLifecycle
{
    public const CACHE_PREFIX = 'company-active:';

    public function __construct(private readonly AuditLogger $audit, private readonly CurrentTenant $tenant) {}

    public function suspend(Company $company, string $reason): Company
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Say why the company is suspended.']);
        }

        if (! $company->is_active) {
            throw ValidationException::withMessages(['company' => 'This company is already suspended or inactive.']);
        }

        DB::transaction(function () use ($company, $reason): void {
            $company->forceFill(['is_active' => false, 'suspended_at' => now(), 'suspension_reason' => mb_substr($reason, 0, 255)])->save();
            $this->audit->custom($company->id, null, 'custom', 'company', $company->id, ['is_active' => true], ['action' => 'company_suspended', 'reason' => mb_substr($reason, 0, 255)]);
        });

        Cache::forget(self::CACHE_PREFIX.$company->id);

        return $company->refresh();
    }

    public function reactivate(Company $company): Company
    {
        if ($company->is_active) {
            throw ValidationException::withMessages(['company' => 'This company is already active.']);
        }

        DB::transaction(function () use ($company): void {
            $company->forceFill(['is_active' => true, 'suspended_at' => null, 'suspension_reason' => null])->save();
            $this->audit->custom($company->id, null, 'custom', 'company', $company->id, ['is_active' => false], ['action' => 'company_reactivated']);
        });

        Cache::forget(self::CACHE_PREFIX.$company->id);

        return $company->refresh();
    }

    /** Is this company allowed to sign in and work? Memoised for 30 s (a suspension also clears it at once on this server). */
    public static function isActive(string $companyId): bool
    {
        return (bool) Cache::remember(self::CACHE_PREFIX.$companyId, 30, fn () => DB::table('companies')->where('id', $companyId)->whereNull('deleted_at')->where('is_active', true)->exists());
    }

    /** The message people of a suspended company see. */
    public static function message(?string $reason = null): string
    {
        return 'This laboratory account is suspended. Please contact the platform administrator.'.($reason ? ' ('.mb_substr($reason, 0, 120).')' : '');
    }
}
