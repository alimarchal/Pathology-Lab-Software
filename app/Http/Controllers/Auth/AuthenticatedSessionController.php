<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Platform\CompanyLifecycle;
use App\Support\Access\NavBuilder;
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

        // is_active / account_type in the credentials make the provider add them to the WHERE clause: disabled users and patient
        // (portal) logins cannot use the staff sign-in.
        if (! Auth::attempt(['email' => $credentials['email'], 'password' => $credentials['password'], 'is_active' => true, 'account_type' => 'staff'], $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey);
            RateLimiter::hit($emailKey, 900);
            $this->auditAttempt($audit, $credentials['email'], 'login_failed');

            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        RateLimiter::clear($throttleKey);
        RateLimiter::clear($emailKey);

        /** @var User $user */
        $user = Auth::user();

        // a suspended company cannot sign in (its data stays intact); only someone who typed the right password learns why
        if ($user->company_id !== null && ! CompanyLifecycle::isActive($user->company_id)) {
            Auth::guard('web')->logout();
            $this->auditAttempt($audit, $credentials['email'], 'login_failed');

            throw ValidationException::withMessages(['email' => CompanyLifecycle::message()]);
        }

        $request->session()->regenerate();

        // Second factor (optional per user): park the half-authenticated login until the TOTP / recovery code is entered.
        if ($user->hasTwoFactorEnabled()) {
            Auth::guard('web')->logout();
            $request->session()->regenerate();
            $request->session()->put('two_factor', ['user_id' => $user->getKey(), 'remember' => $request->boolean('remember'), 'expires' => now()->addMinutes(5)->timestamp]);

            return redirect()->route('two-factor.challenge');
        }

        $user->forceFill(['last_login_at' => now()])->saveQuietly();

        if ($user->company_id !== null) {
            $audit->custom($user->company_id, $user->default_branch_id, 'login', $user->getMorphClass(), $user->id);
        }

        return redirect()->intended(app(NavBuilder::class)->landing($user)['href']);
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
