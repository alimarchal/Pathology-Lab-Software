<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Access\TwoFactorService;
use App\Services\AuditLogger;
use App\Support\Access\NavBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Second step of a staff login when TOTP is enabled. The password step parked the user id in the (regenerated) session. */
class TwoFactorChallengeController extends Controller
{
    public function create(Request $request): Response|RedirectResponse
    {
        return $this->pending($request) === null ? redirect()->route('login') : Inertia::render('Auth/TwoFactorChallenge');
    }

    public function store(Request $request, TwoFactorService $twoFactor, AuditLogger $audit): RedirectResponse
    {
        $pending = $this->pending($request);

        if ($pending === null) {
            return redirect()->route('login');
        }

        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $key = 'two-factor:'.$pending['user_id'];

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $request->session()->forget('two_factor');
            throw ValidationException::withMessages(['code' => 'Too many attempts. Sign in again in a few minutes.']);
        }

        $user = User::query()->whereKey($pending['user_id'])->where('is_active', true)->first();

        if ($user === null || ! $twoFactor->check($user, $data['code'])) {
            RateLimiter::hit($key, 300);

            throw ValidationException::withMessages(['code' => 'That code is not valid.']);
        }

        RateLimiter::clear($key);
        Auth::guard('web')->login($user, $pending['remember']);
        $request->session()->forget('two_factor');
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->saveQuietly();

        if ($user->company_id !== null) {
            $audit->custom($user->company_id, $user->default_branch_id, 'login', $user->getMorphClass(), $user->id, null, ['two_factor' => true]);
        }

        return redirect()->intended(app(NavBuilder::class)->landing($user)['href']);
    }

    /** @return array{user_id: string, remember: bool}|null */
    private function pending(Request $request): ?array
    {
        $p = $request->session()->get('two_factor');

        return is_array($p) && ($p['expires'] ?? 0) >= now()->timestamp ? $p : null;
    }
}
