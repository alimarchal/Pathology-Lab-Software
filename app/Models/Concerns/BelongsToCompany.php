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
            $tenant = app(CurrentTenant::class);
            $tenantCompany = $tenant->companyId();

            // Fail closed on writes too: without a resolved tenant (and no explicit bypass) nothing may be created.
            if ($tenantCompany === null && ! $tenant->isBypassed()) {
                throw new TenantViolationException('No tenant context: use an authenticated user, runAs() or withoutTenancy().');
            }

            if ($model->company_id === null) {
                if ($tenantCompany === null) {
                    throw new TenantViolationException('company_id is required when creating without a tenant.');
                }

                $model->company_id = $tenantCompany;
            } elseif ($tenantCompany !== null && (string) $model->company_id !== $tenantCompany) {
                throw new TenantViolationException('Cannot create a row for another company.');
            }
        });

        static::updating(function ($model): void {
            $tenant = app(CurrentTenant::class);
            $tenantCompany = $tenant->companyId();

            if ($tenantCompany === null && ! $tenant->isBypassed()) {
                throw new TenantViolationException('No tenant context: cannot modify tenant rows.');
            }

            if ($tenantCompany !== null && (string) $model->getOriginal('company_id') !== $tenantCompany) {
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
