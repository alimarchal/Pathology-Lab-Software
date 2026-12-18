<?php

namespace App\Support\Tenancy;

use App\Models\Branch;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Resolves "who is the tenant right now": company from the authenticated user (or an explicit
 * override in jobs/seeders/tests), branch from the session (copied here by the ResolveTenant middleware).
 *
 * Scope states (FAIL CLOSED by default, in web, console and queue alike):
 *  - bypassed (withoutTenancy)            -> no filtering, for system tasks only
 *  - company override (runAs)             -> filter by that company
 *  - authenticated tenant user            -> filter by the user's company
 *  - platform admin with an acting company -> filter by that company (set through ActAsCompany, audited)
 *  - anything else (guest, console, queue job without company, platform admin without acting company) -> matches nothing
 */
class CurrentTenant
{
    private ?string $companyOverride = null;

    private bool $companyOverrideSet = false;

    private ?string $branchId = null;

    private bool $branchSet = false;

    /** True when the signed-in user has NO usable branch and may not see "all branches": branch-level rows then match nothing. */
    private bool $branchLocked = false;

    private int $bypass = 0;

    /** True on the bench routes (see AllowTransferredWork): samples and orders on a live transfer INTO the current branch are visible there. */
    private bool $seesTransferred = false;

    /** @var array{0: string, 1: ?string}|null [user id, patient id] */
    private ?array $portalPatientCache = null;

    /** @var array{0: string, 1: ?string}|null [user id, referrer id] */
    private ?array $referrerCache = null;

    /** Company a platform admin explicitly entered (from the session); ignored for tenant users. */
    private ?string $actingCompanyId = null;

    public function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    /** True for a patient-portal login (users.account_type = 'patient'): such a user may only see their own patient's records. */
    public function isPortalUser(): bool
    {
        return $this->bypass === 0 && $this->user()?->account_type === 'patient';
    }

    /** The patient a portal user belongs to (memoised per request); null for staff or when the account is missing/disabled. */
    public function portalPatientId(): ?string
    {
        $user = $this->user();

        if ($user === null || $user->account_type !== 'patient') {
            return null;
        }

        if ($this->portalPatientCache === null || $this->portalPatientCache[0] !== $user->getKey()) {
            $patientId = DB::table('patient_portal_accounts')
                ->where('user_id', $user->getKey())->where('is_active', true)->whereNull('deleted_at')->value('patient_id');
            $this->portalPatientCache = [$user->getKey(), $patientId];
        }

        return $this->portalPatientCache[1];
    }

    /** True for a referring-doctor portal login (users.account_type = 'referrer'): such a user only sees the orders that name their referrer. */
    public function isReferrerUser(): bool
    {
        return $this->bypass === 0 && $this->user()?->account_type === 'referrer';
    }

    /** The referrer (doctor / clinic) a doctor-portal user belongs to (memoised per request); null for anyone else or when the account is missing / disabled. */
    public function portalReferrerId(): ?string
    {
        $user = $this->user();

        if ($user === null || $user->account_type !== 'referrer') {
            return null;
        }

        if ($this->referrerCache === null || $this->referrerCache[0] !== $user->getKey()) {
            // a doctor who was deactivated or deleted in the referrer master loses the portal with it
            $id = DB::table('referrer_portal_accounts as a')
                ->join('referrers as r', fn ($j) => $j->on('r.company_id', '=', 'a.company_id')->on('r.id', '=', 'a.referrer_id'))
                ->where('a.user_id', $user->getKey())->where('a.is_active', true)->whereNull('a.deleted_at')
                ->where('r.is_active', true)->whereNull('r.deleted_at')->value('a.referrer_id');
            $this->referrerCache = [$user->getKey(), $id];
        }

        return $this->referrerCache[1];
    }

    public function allowTransferred(bool $on = true): void
    {
        $this->seesTransferred = $on;
    }

    public function seesTransferred(): bool
    {
        return $this->seesTransferred && $this->bypass === 0;
    }

    public function isBypassed(): bool
    {
        return $this->bypass > 0;
    }

    public function companyId(): ?string
    {
        if ($this->bypass > 0) {
            return null;
        }

        if ($this->companyOverrideSet) {
            return $this->companyOverride;
        }

        $user = $this->user();

        if ($user === null) {
            return null;
        }

        return $user->company_id ?? $this->actingCompanyId;
    }

    /** True when a query on a tenant table must return nothing: no bypass and no resolvable company. */
    public function failClosed(): bool
    {
        if ($this->bypass > 0) {
            return false;
        }

        return $this->companyId() === null;
    }

    public function actingCompanyId(): ?string
    {
        return $this->actingCompanyId;
    }

    public function setActingCompanyId(?string $companyId): void
    {
        $this->actingCompanyId = $companyId;
    }

    public function branchId(): ?string
    {
        if ($this->bypass > 0) {
            return null;
        }

        if ($this->branchSet) {
            return $this->branchId;
        }

        return $this->companyOverrideSet ? null : $this->user()?->default_branch_id;
    }

    public function setBranchId(?string $branchId): void
    {
        $this->branchId = $branchId;
        $this->branchSet = true;
        $this->branchLocked = false;
    }

    /**
     * Fail closed for a user who is tied to branches but has none left that is usable (no assignment, or every assigned branch closed)
     * and lacks `branches.view_all`: "no current branch" must NOT mean "all branches" for them.
     */
    public function lockOutOfBranches(): void
    {
        $this->branchId = null;
        $this->branchSet = true;
        $this->branchLocked = true;
    }

    public function isBranchLocked(): bool
    {
        return $this->bypass === 0 && $this->branchLocked && ! $this->companyOverrideSet;
    }

    /** Branch ids the user may work in: all company branches with `branches.view_all`, else the branch_user rows. */
    public function accessibleBranchIds(?User $user = null): array
    {
        $user ??= $this->user();

        $companyId = $user?->company_id ?? ($user !== null ? $this->actingCompanyId : null);

        if ($user === null || $companyId === null) {
            return [];
        }

        return $this->withoutTenancy(function () use ($user, $companyId) {
            if ($user->company_id === null || $user->can('branches.view_all')) {
                return Branch::query()->where('company_id', $companyId)->where('is_active', true)->pluck('id')->all();
            }

            return $user->branches()->where('branches.is_active', true)->pluck('branches.id')->all();
        });
    }

    /** Run code as a given company (and optionally branch), e.g. in queue jobs, seeders and tests. */
    public function runAs(string $companyId, ?string $branchId, Closure $callback): mixed
    {
        $previous = [$this->companyOverride, $this->companyOverrideSet, $this->branchId, $this->branchSet, $this->branchLocked];
        $this->branchLocked = false;
        $this->companyOverride = $companyId;
        $this->companyOverrideSet = true;
        $this->branchId = $branchId;
        $this->branchSet = true;

        try {
            return $callback();
        } finally {
            [$this->companyOverride, $this->companyOverrideSet, $this->branchId, $this->branchSet, $this->branchLocked] = $previous;
        }
    }

    /**
     * Switch the tenant scopes back ON inside a withoutTenancy() block (e.g. a seeder that onboards several companies in one bypass): the code
     * then names its company with runAs() and is confined to it again. The outer bypass is restored afterwards.
     */
    public function withTenancy(Closure $callback): mixed
    {
        $saved = $this->bypass;
        $this->bypass = 0;

        try {
            return $callback();
        } finally {
            $this->bypass = $saved;
        }
    }

    /** Run code with all tenant scopes and write guards off (system tasks only). */
    public function withoutTenancy(Closure $callback): mixed
    {
        $this->bypass++;

        try {
            return $callback();
        } finally {
            $this->bypass--;
        }
    }
}
