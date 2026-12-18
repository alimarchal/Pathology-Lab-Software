<?php

namespace App\Http\Middleware\Insurance;

use App\Services\Insurance\InsuranceSettings;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The insurance section does not exist for a lab that has not switched it on (or whose plan excludes it): 404, as if the pages were never built. */
class EnsureInsuranceEnabled
{
    public function __construct(private readonly CurrentTenant $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(InsuranceSettings::enabled($this->tenant->companyId()), 404);

        return $next($request);
    }
}
