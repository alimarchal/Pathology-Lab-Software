<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Symfony\Component\HttpFoundation\Response;

/**
 * `token.permission:orders.view,orders.create` (ANY of the listed). Both must hold: the token carries the ability (a token can be
 * narrower than its owner) AND the user still has the permission right now (revoking a role or adding a deny takes effect at once).
 */
class TokenPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        foreach ($permissions as $permission) {
            if ($user !== null && $user->tokenCan($permission) && $user->can($permission)) {
                return $next($request);
            }
        }

        throw new MissingAbilityException($permissions);
    }
}
