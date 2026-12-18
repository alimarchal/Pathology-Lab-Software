<?php

namespace App\Http\Controllers\Doctor;

use App\Http\Controllers\Controller;
use App\Models\Party\ReferrerPortalAccount;
use App\Services\Access\AccessAudit;
use App\Services\Access\CredentialVerifier;
use App\Services\Access\TwoFactorService;
use App\Services\Referrer\ReferrerPortalService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Referring-doctor sign-in and sign-out. Separate from the staff and patient logins: only account_type = referrer can pass. */
class DoctorSessionController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Doctor/Login');
    }

    public function store(Request $request, CredentialVerifier $verifier, ReferrerPortalService $portal, TwoFactorService $twoFactor, AccessAudit $access): RedirectResponse
    {
        $data = $request->validate(['login' => ['required', 'string', 'max:255'], 'password' => ['required', 'string', 'max:1000'], 'otp' => ['nullable', 'string', 'max:20']]);
        $username = $portal->usernameFrom($data['login']);
        $tenant = app(CurrentTenant::class);

        $found = $tenant->withoutTenancy(fn () => DB::table('users as u')->join('referrer_portal_accounts as a', 'a.user_id', '=', 'u.id')
            ->where('u.email', $username)->where('u.account_type', 'referrer')->whereNull('a.deleted_at')->value('a.id'));
        $account = $found === null ? null : $tenant->withoutTenancy(fn () => ReferrerPortalAccount::query()->find($found));

        // a locked account refuses even the right password, so the lock cannot be tested for by guessing
        if ($account !== null && $portal->isLocked($account)) {
            $access->log('doctor_login_locked', 'user', (string) $account->user_id, null, ['portal' => 'doctor'], $account->company_id);

            throw ValidationException::withMessages(['login' => 'This account is locked after too many wrong passwords. Try again in '.max(1, (int) ceil(now()->diffInMinutes($account->locked_until, false))).' minutes or ask the lab.'])->status(423);
        }

        try {
            $user = $verifier->verify($request, $username, $data['password'], 'referrer', 'doctor');
        } catch (ValidationException $e) {
            if ($account !== null && $e->status === 422 && $portal->recordFailure($account)) {
                $access->log('doctor_login_locked', 'user', (string) $account->user_id, null, ['portal' => 'doctor'], $account->company_id);
            }

            throw $e;
        }

        if ($account === null || ! $account->is_active) {
            throw ValidationException::withMessages(['login' => __('auth.failed')]);
        }

        if ($portal->temporaryPasswordExpired($account)) {
            throw ValidationException::withMessages(['login' => 'Your temporary password has expired. Ask the lab for a new one.']);
        }

        if ($user->hasTwoFactorEnabled() && ! $twoFactor->check($user, (string) ($data['otp'] ?? ''))) {
            throw ValidationException::withMessages(['otp' => 'A valid two-factor code is required.']);
        }

        // ONE session per account: the slot is taken atomically, so two simultaneous sign-ins cannot both win
        $token = $portal->claimSession($account);

        if ($token === null) {
            $access->log('doctor_login_refused_active_session', $user->getMorphClass(), $user->id, null, ['portal' => 'doctor'], $user->company_id);

            throw ValidationException::withMessages(['login' => 'This account is already in use. Sign out on the other device, wait a few minutes, or ask the lab to release it.'])->status(409);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();   // a session id planted before sign-in is worthless afterwards
        $request->session()->put('referrer_session_token', $token);
        $user->forceFill(['last_login_at' => now()])->saveQuietly();
        $access->log('doctor_login', $user->getMorphClass(), $user->id, null, ['portal' => 'doctor'], $user->company_id);

        return redirect()->intended(route('doctor.home'));
    }

    public function destroy(Request $request, AccessAudit $access, ReferrerPortalService $portal): RedirectResponse
    {
        $user = $request->user();

        if ($user?->company_id !== null) {
            $access->log('doctor_logout', $user->getMorphClass(), $user->id, null, ['portal' => 'doctor'], $user->company_id);
            $account = app(CurrentTenant::class)->withoutTenancy(fn () => ReferrerPortalAccount::query()->where('user_id', $user->getKey())->first());

            if ($account !== null && $request->session()->get('referrer_session_token') !== null) {
                $portal->releaseSession($account);   // only the session that holds the slot may free it
            }
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('doctor.login');
    }
}
