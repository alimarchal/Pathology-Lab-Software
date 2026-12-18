<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Query\Builder;

/**
 * Query-builder counterpart of the Eloquent CompanyScope, for the raw `DB::table(...)` calls that bypass it:
 *
 *     DB::table('order_items as oi')->forCompany()->where('oi.order_id', $id)->get();
 *
 * Same rules as the model scope: no resolvable tenant and no explicit bypass -> matches nothing (fail closed); a tenant (user, runAs, acting
 * company) -> `<table or alias>.company_id = ?`; withoutTenancy() -> no filter. Pass a company id to filter by it explicitly (jobs that loop over companies).
 * tests/Feature/Security/RawQueryTenantGuardTest.php fails the build for a raw call on a tenant table that neither names company_id nor uses this.
 */
final class RawQueryScope
{
    public static function register(): void
    {
        if (Builder::hasMacro('forCompany')) {
            return;
        }

        Builder::macro('forCompany', function (?string $companyId = null) {
            /** @var Builder $this */
            $tenant = app(CurrentTenant::class);

            if ($companyId === null && $tenant->failClosed()) {
                return $this->whereRaw('1 = 0');
            }

            $id = $companyId ?? $tenant->companyId();
            if ($id === null) {
                return $this;   // explicit withoutTenancy(): system task
            }

            $from = is_string($this->from) ? $this->from : null;
            $qualifier = $from === null ? null : (preg_split('/\s+as\s+/i', $from)[1] ?? $from);

            return $this->where(($qualifier === null ? '' : $qualifier.'.').'company_id', $id);
        });
    }
}
