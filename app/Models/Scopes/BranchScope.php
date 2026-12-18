<?php

namespace App\Models\Scopes;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class BranchScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $tenant = app(CurrentTenant::class);
        $branchId = $tenant->branchId();

        // A patient login has no branch (a patient is company-level and may be seen at several branches). Models that carry PortalPatientScope are
        // limited to that one patient instead; every other branch-level model stays invisible to patient logins (fail closed).
        if ($branchId === null && ($tenant->isPortalUser() || $tenant->isReferrerUser()) && $model::hasGlobalScope(PortalPatientScope::class)) {
            return;
        }

        if ($branchId === null) {
            // a user with no usable branch (and no view_all) sees no branch-level row at all, not every branch's
            if ($tenant->isBranchLocked()) {
                $builder->whereRaw('1 = 0');
            }

            return;
        }

        $column = $model->qualifyColumn('branch_id');

        // Tables where branch_id may be NULL (settings, templates...) keep their company-wide rows visible.
        if (property_exists($model, 'branchOptional') && $model->branchOptional) {
            $builder->where(fn (Builder $q) => $q->where($column, $branchId)->orWhereNull($column));

            return;
        }

        // Samples (and their orders) that travel INTO this branch on a live transfer are visible here too, on the bench routes only.
        if ($tenant->seesTransferred() && property_exists($model, 'transferVisibleVia') && $model->transferVisibleVia !== null) {
            $table = $model->getTable();
            $exists = $model->transferVisibleVia === 'sample'
                ? "SELECT 1 FROM sample_transfers st WHERE st.company_id = {$table}.company_id AND st.sample_id = {$table}.id AND st.to_branch_id = ? AND st.status IN ('in_transit','received')"
                : "SELECT 1 FROM sample_transfers st JOIN samples ts ON ts.company_id = st.company_id AND ts.id = st.sample_id WHERE st.company_id = {$table}.company_id AND ts.order_id = {$table}.id AND st.to_branch_id = ? AND st.status IN ('in_transit','received')";
            $builder->where(fn (Builder $q) => $q->where($column, $branchId)->orWhereRaw("EXISTS ({$exists})", [$branchId]));

            return;
        }

        $builder->where($column, $branchId);
    }
}
