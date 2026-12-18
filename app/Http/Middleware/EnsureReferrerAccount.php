<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Doctor-portal routes are for referring-doctor logins only (staff would otherwise see a page that is empty at best and confusing at worst). */
class EnsureReferrerAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->isReferrerUser() === true, 403, 'This area is for doctor logins.');

        return $next($request);
    }
}
