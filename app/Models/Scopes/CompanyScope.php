<?php

namespace App\Models\Scopes;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class CompanyScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $tenant = app(CurrentTenant::class);

        if ($tenant->failClosed()) {
            $builder->whereRaw('1 = 0');

            return;
        }

        if (($companyId = $tenant->companyId()) !== null) {
            $builder->where($model->qualifyColumn('company_id'), $companyId);
        }
        // else: explicit withoutTenancy() bypass (failClosed() handled every other case above)
    }
}
