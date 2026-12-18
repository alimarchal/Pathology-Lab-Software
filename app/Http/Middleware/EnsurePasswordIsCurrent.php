<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Access\PasswordState;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Temporary passwords (new staff user, admin reset, portal login) must be replaced at first sign-in. Until then the only reachable
 * pages are the change-password screen and logout. A temporary password that expired signs the user out with a message.
 */
class EnsurePasswordIsCurrent
{
    public function __construct(private readonly PasswordState $state) {}

    /** Route names usable while a password change is pending. */
    private const ALLOWED = ['password.change', 'password.update', 'portal.password', 'portal.password.update', 'logout', 'portal.logout', 'doctor.password', 'doctor.password.update', 'doctor.logout', 'lab.notifications.unread'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || $user->company_id === null) {
            return $next($request);
        }

        $pending = $this->state->pending($user);

        if ($pending === null) {
            return $next($request);
        }

        if ($pending['expired']) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson()
                ? response()->json(['error' => ['code' => 'temporary_password_expired', 'message' => 'The temporary password has expired. Ask an administrator for a new one.']], 401)
                : redirect()->route($user->isReferrerUser() ? 'doctor.login' : ($user->isPortalUser() ? 'portal.login' : 'login'))->with('error', 'The temporary password has expired. Ask an administrator for a new one.');
        }

        if (in_array($request->route()?->getName(), self::ALLOWED, true)) {
            return $next($request);
        }

        return $request->expectsJson()
            ? response()->json(['error' => ['code' => 'password_change_required', 'message' => 'You must change your temporary password first.']], 403)
            : redirect()->route($user->isReferrerUser() ? 'doctor.password' : ($user->isPortalUser() ? 'portal.password' : 'password.change'));
    }
}
