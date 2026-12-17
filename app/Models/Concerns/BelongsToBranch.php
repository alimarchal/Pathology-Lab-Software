<?php

namespace App\Models\Concerns;

use App\Exceptions\TenantViolationException;
use App\Models\Branch;
use App\Models\Scopes\BranchScope;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Global branch scope (current branch from CurrentTenant) + auto-fill of branch_id. Use with BelongsToCompany. */
trait BelongsToBranch
{
    public static function bootBelongsToBranch(): void
    {
        static::addGlobalScope(new BranchScope);

        static::creating(function ($model): void {
            $tenantBranch = app(CurrentTenant::class)->branchId();

            if ($model->branch_id === null) {
                $model->branch_id = $tenantBranch;
            } elseif ($tenantBranch !== null && (int) $model->branch_id !== $tenantBranch) {
                throw new TenantViolationException('Cannot create a row for a branch other than the current one.');
            }
        });
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Query across all branches the user can see in the company. */
    public static function allBranches()
    {
        return static::withoutGlobalScope(BranchScope::class);
    }
}
