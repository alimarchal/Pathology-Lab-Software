<?php

namespace App\Http\Middleware\Reports;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Report-management routes are for staff logins; a patient login is refused even if it somehow held a permission. */
class StaffOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if($request->user()?->isPortalUser() === true, 403, 'This area is for laboratory staff.');

        return $next($request);
    }
}
