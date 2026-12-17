<?php

namespace App\Jobs\Middleware;

use App\Support\Tenancy\CurrentTenant;
use Closure;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

/**
 * Job middleware: wraps handle() in CurrentTenant::runAs() with the company (and branch) the job was dispatched for,
 * and binds the Spatie permission team. A job without company_id fails instead of running unscoped.
 */
class RunAsTenant
{
    public function handle(object $job, Closure $next): mixed
    {
        $companyId = $job->tenantCompanyId ?? null;

        if (! is_string($companyId)) {
            throw new RuntimeException(get_class($job).' must be dispatched with a company id (use ->forTenant()).');
        }

        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($companyId);

        try {
            return app(CurrentTenant::class)->runAs($companyId, $job->tenantBranchId ?? null, fn () => $next($job));
        } finally {
            $registrar->setPermissionsTeamId($previous);
        }
    }
}
