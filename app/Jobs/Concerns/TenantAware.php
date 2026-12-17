<?php

namespace App\Jobs\Concerns;

use App\Jobs\Middleware\RunAsTenant;

/**
 * Use on every queued job that touches tenant tables:
 *
 *     SendReportJob::dispatch($id)->... // inside the job constructor: $this->forTenant($companyId, $branchId);
 *
 * The queue worker has no user, so without a company the tenant scope matches nothing; RunAsTenant restores it per job.
 */
trait TenantAware
{
    public ?string $tenantCompanyId = null;

    public ?string $tenantBranchId = null;

    public function forTenant(string $companyId, ?string $branchId = null): static
    {
        $this->tenantCompanyId = $companyId;
        $this->tenantBranchId = $branchId;

        return $this;
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [new RunAsTenant];
    }
}
