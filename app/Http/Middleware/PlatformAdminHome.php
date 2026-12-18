<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A platform admin who has not entered a company has no dashboard (it would be a 403): send them to the platform console instead. */
class PlatformAdminHome
{
    public function __construct(private readonly CurrentTenant $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && $user->isPlatformAdmin() && $this->tenant->actingCompanyId() === null && $request->isMethod('GET') && ! $request->expectsJson()) {
            return redirect()->route('platform.console');
        }

        return $next($request);
    }
}
