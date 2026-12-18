<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Access\AccessAudit;
use App\Services\PatientPortalService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Addendum 19: one active session per patient account. A session that no longer owns the account's slot (the patient signed in elsewhere after
 * it went idle, or staff released it) is signed out here; a session idle longer than `lab.portal_idle_minutes` is signed out too.
 * Staff accounts are not affected.
 */
class EnforcePortalSession
{
    public function __construct(private readonly PatientPortalService $portal, private readonly AccessAudit $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || $user->company_id === null || ! $user->isPortalUser()) {
            return $next($request);
        }

        $state = $this->portal->checkSession((string) $user->getKey(), $request->session()->get('portal_session_token'));

        if ($state === 'ok') {
            return $next($request);
        }

        $this->audit->log($state === 'idle' ? 'portal_session_idle_expired' : 'portal_session_ended', $user->getMorphClass(), $user->id, null, ['portal' => true], $user->company_id);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $message = $state === 'idle' ? 'You were signed out after a period of inactivity.' : 'This session ended because the account was signed in elsewhere or released by the lab.';

        return $request->expectsJson()
            ? response()->json(['error' => ['code' => 'portal_session_ended', 'message' => $message]], 401)
            : redirect()->route('portal.login')->with('error', $message);
    }
}
