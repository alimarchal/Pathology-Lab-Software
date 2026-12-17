<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Portal routes are for patient logins only (staff would otherwise see every patient's rows: PortalPatientScope only restricts patients). */
class EnsurePortalAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->isPortalUser() === true, 403, 'This area is for patient logins.');

        return $next($request);
    }
}
