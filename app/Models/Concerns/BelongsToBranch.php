<?php

namespace App\Models\Concerns;

use App\Exceptions\TenantViolationException;
use App\Models\Branch;
use App\Models\Scopes\BranchScope;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Global branch scope (current branch from CurrentTenant) + auto-fill of branch_id. Use with BelongsToCompany.
 * Writes need a concrete, accessible branch unless the model sets `public bool $branchOptional = true`.
 */
trait BelongsToBranch
{
    public static function bootBelongsToBranch(): void
    {
        static::addGlobalScope(new BranchScope);

        static::creating(function ($model): void {
            $tenant = app(CurrentTenant::class);
            $tenantBranch = $tenant->branchId();

            if ($model->branch_id === null) {
                $model->branch_id = $tenantBranch;
            } elseif ($tenantBranch !== null && (string) $model->branch_id !== $tenantBranch) {
                throw new TenantViolationException('Cannot create a row for a branch other than the current one.');
            }

            if ($tenant->isBypassed()) {
                return;
            }

            $optional = property_exists($model, 'branchOptional') && $model->branchOptional;

            // Branch-owned documents need a concrete branch ("all branches" view or no branch is not enough to write).
            if ($model->branch_id === null) {
                if (! $optional) {
                    throw new TenantViolationException('A concrete branch is required: pick a branch before creating this record.');
                }

                return;
            }

            // A signed-in user may only write into a branch they can access (the composite FK still pins it to the company).
            $user = $tenant->user();

            if ($user !== null && ! in_array((string) $model->branch_id, $tenant->accessibleBranchIds($user), true)) {
                throw new TenantViolationException('You do not have access to this branch.');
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
