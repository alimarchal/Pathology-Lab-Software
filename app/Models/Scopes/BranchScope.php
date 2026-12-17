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
        $branchId = app(CurrentTenant::class)->branchId();

        if ($branchId === null) {
            return;
        }

        $column = $model->qualifyColumn('branch_id');

        // Tables where branch_id may be NULL (settings, templates...) keep their company-wide rows visible.
        if (property_exists($model, 'branchOptional') && $model->branchOptional) {
            $builder->where(fn (Builder $q) => $q->where($column, $branchId)->orWhereNull($column));

            return;
        }

        $builder->where($column, $branchId);
    }
}
