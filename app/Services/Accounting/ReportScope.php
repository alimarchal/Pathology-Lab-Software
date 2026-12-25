<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingException;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;

/**
 * Who a report is for: the company (always, taken from the tenant context, fail closed) and the branches the reader may see.
 * A user without branches.view_all only ever gets their own branches, whatever branch_id they ask for.
 */
final class ReportScope
{
    /** @param  list<string>|null  $branchIds  null = every branch of the company */
    public function __construct(public readonly string $companyId, public readonly ?array $branchIds = null, public readonly ?string $departmentId = null) {}

    /** @param  string|null  $branch  a branch id, 'all', or null = the branch the user currently works in (all branches when none) */
    public static function resolve(CurrentTenant $tenant, ?string $branch = null, ?string $departmentId = null): self
    {
        $companyId = $tenant->companyId() ?? throw new AccountingException('No company in context.', 'no_company', 403);
        $user = $tenant->user();

        $allowed = null;
        if ($user !== null && $user->company_id !== null && ! $user->can('branches.view_all')) {
            $allowed = $tenant->accessibleBranchIds($user);
        }

        $wanted = $branch === 'all' ? null : ($branch ?? $tenant->branchId());

        if ($wanted !== null && $allowed !== null && ! in_array($wanted, $allowed, true)) {
            throw new AccountingException('You do not have access to this branch.', 'branch_forbidden', 403);
        }

        return new self($companyId, $wanted !== null ? [$wanted] : $allowed, $departmentId);
    }

    /** True for someone who works in every open branch of the company: only they decide things that touch the books of all branches. */
    public static function worksInEveryBranch(CurrentTenant $tenant, User $user): bool
    {
        $companyId = $tenant->companyId();

        return $companyId !== null && (new self($companyId, $tenant->accessibleBranchIds($user)))->coversCompany();
    }

    /** True when the scope holds every open branch of the company (a lab with one branch, or a reader who works in all of them). */
    public function coversCompany(): bool
    {
        return $this->branchIds === null || DB::table('branches')->where('company_id', $this->companyId)->where('is_active', true)->whereNull('deleted_at')->whereNotIn('id', $this->branchIds)->doesntExist();
    }
}
