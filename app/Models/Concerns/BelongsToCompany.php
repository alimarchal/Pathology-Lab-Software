<?php

namespace App\Models\Concerns;

use App\Exceptions\TenantViolationException;
use App\Models\Company;
use App\Models\Scopes\CompanyScope;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Global company scope + automatic company_id on create. A write that targets another
 * company than the current tenant throws; the database composite FKs are the second line of defence.
 */
trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope(new CompanyScope);

        static::creating(function ($model): void {
            $tenantCompany = app(CurrentTenant::class)->companyId();

            if ($model->company_id === null) {
                $model->company_id = $tenantCompany;
            } elseif ($tenantCompany !== null && (int) $model->company_id !== $tenantCompany) {
                throw new TenantViolationException('Cannot create a row for another company.');
            }
        });

        static::updating(function ($model): void {
            $tenantCompany = app(CurrentTenant::class)->companyId();

            if ($tenantCompany !== null && (int) $model->getOriginal('company_id') !== $tenantCompany) {
                throw new TenantViolationException('Cannot modify a row of another company.');
            }

            if ($model->isDirty('company_id')) {
                throw new TenantViolationException('company_id is immutable.');
            }
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
