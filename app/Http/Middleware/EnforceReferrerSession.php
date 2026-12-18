<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Access\AccessAudit;
use App\Services\Referrer\ReferrerPortalService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Doctor-portal logins only (staff and patients pass straight through):
 *  1. A wall: a referrer account may reach `doctor.*` routes and nothing else, so a staff screen that forgot a permission check is still closed to it.
 *  2. ONE active session per account: a session that no longer owns the account's slot (signed in elsewhere after it went idle, released or disabled by
 *     staff) or that has been idle too long is signed out here.
 */
class EnforceReferrerSession
{
    public function __construct(private readonly ReferrerPortalService $portal, private readonly AccessAudit $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || $user->company_id === null || ! $user->isReferrerUser()) {
            return $next($request);
        }

        $name = (string) $request->route()?->getName();

        if (! str_starts_with($name, 'doctor.')) {
            abort(403, 'This login is for the doctor portal only.');
        }

        $state = $this->portal->checkSession((string) $user->getKey(), $request->session()->get('referrer_session_token'));

        if ($state === 'ok') {
            return $next($request);
        }

        $this->audit->log(match ($state) {
            'idle' => 'referrer_session_idle_expired', 'disabled' => 'referrer_session_disabled', default => 'referrer_session_ended',
        }, $user->getMorphClass(), $user->id, null, ['portal' => 'doctor'], $user->company_id);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $message = match ($state) {
            'idle' => 'You were signed out after a period of inactivity.',
            'disabled' => 'This portal login has been switched off. Please contact the laboratory.',
            default => 'This session ended because the account was signed in elsewhere or released by the lab.',
        };

        return $request->expectsJson()
            ? response()->json(['error' => ['code' => 'doctor_session_ended', 'message' => $message]], 401)
            : redirect()->route('doctor.login')->with('error', $message);
    }
}
