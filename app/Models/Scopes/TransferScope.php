<?php

namespace App\Models\Scopes;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** A transfer belongs to two branches: it is visible from the sending and from the receiving one, never from any other branch. */
class TransferScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $tenant = app(CurrentTenant::class);
        $branchId = $tenant->branchId();

        if ($branchId === null) {
            if ($tenant->isBranchLocked()) {
                $builder->whereRaw('1 = 0');
            }

            return;
        }

        $builder->where(fn (Builder $q) => $q->where($model->qualifyColumn('from_branch_id'), $branchId)->orWhere($model->qualifyColumn('to_branch_id'), $branchId));
    }
}
