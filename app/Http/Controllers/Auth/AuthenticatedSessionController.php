<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        // normalise before validating/throttling so Foo@x.com and foo@x.com share one bucket
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);

        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:1000'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        // Two limiters: per email+IP (5/min) and per email alone (10/15 min) so spreading attempts over many IPs does not help.
        $throttleKey = Str::transliterate($credentials['email'].'|'.$request->ip());
        $emailKey = 'login-email:'.sha1($credentials['email']);

        if (RateLimiter::tooManyAttempts($throttleKey, 5) || RateLimiter::tooManyAttempts($emailKey, 10)) {
            event(new Lockout($request));
            $this->auditAttempt($audit, $credentials['email'], 'lockout');

            $seconds = max(RateLimiter::availableIn($throttleKey), RateLimiter::availableIn($emailKey));

            throw ValidationException::withMessages([
                'email' => __('auth.throttle', ['seconds' => $seconds, 'minutes' => ceil($seconds / 60)]),
            ]);
        }

        // is_active in the credentials makes the provider add it to the WHERE clause: disabled users cannot sign in.
        if (! Auth::attempt(['email' => $credentials['email'], 'password' => $credentials['password'], 'is_active' => true], $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey);
            RateLimiter::hit($emailKey, 900);
            $this->auditAttempt($audit, $credentials['email'], 'login_failed');

            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        RateLimiter::clear($throttleKey);
        RateLimiter::clear($emailKey);
        $request->session()->regenerate();

        /** @var User $user */
        $user = Auth::user();
        $user->forceFill(['last_login_at' => now()])->saveQuietly();

        if ($user->company_id !== null) {
            $audit->custom($user->company_id, $user->default_branch_id, 'login', $user->getMorphClass(), $user->id);
        }

        return redirect()->intended(route('dashboard'));
    }

    /** Failed sign-ins are audited against the matching account's company (unknown e-mails have no tenant to log under). */
    private function auditAttempt(AuditLogger $audit, string $email, string $event): void
    {
        $user = User::query()->where('email', $email)->first();

        if ($user?->company_id !== null) {
            $audit->custom($user->company_id, null, $event, $user->getMorphClass(), $user->id);
        }
    }

    public function destroy(Request $request, AuditLogger $audit): RedirectResponse
    {
        $user = Auth::user();

        if ($user?->company_id !== null) {
            $audit->custom($user->company_id, $user->default_branch_id, 'logout', $user->getMorphClass(), $user->id);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
