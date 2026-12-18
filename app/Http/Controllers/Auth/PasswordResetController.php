<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use App\Services\Access\AccessAudit;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Staff "forgot password": e-mail a signed one-time link (60 minutes), then set a new password. Only ACTIVE STAFF accounts take part (patient
 * logins are reset at the counter; disabled users stay disabled). The answer never reveals whether an address exists. Both steps are throttled
 * (`password-reset` limiter: per IP and per address), every outcome is audited, and a successful reset ends every other session and API token.
 */
class PasswordResetController extends Controller
{
    private const CONDITIONS = ['account_type' => 'staff', 'is_active' => true];

    public function request(): Response
    {
        return Inertia::render('Auth/ForgotPassword');
    }

    public function email(ForgotPasswordRequest $request, AccessAudit $audit): RedirectResponse
    {
        $email = $request->validated('email');

        $status = Password::sendResetLink(['email' => $email] + self::CONDITIONS);

        if ($status === Password::RESET_LINK_SENT) {
            $user = User::query()->where('email', $email)->first();
            if ($user?->company_id !== null) {
                $audit->log('password_reset_requested', $user->getMorphClass(), $user->id, null, [], $user->company_id);
            }
        }

        // same answer for "sent", "no such staff account" and "asked again too soon": no account enumeration
        return back()->with('success', 'If that address belongs to an active account, a reset link is on its way. It works for 60 minutes.');
    }

    public function form(Request $request, string $token): Response
    {
        return Inertia::render('Auth/ResetPassword', ['token' => $token, 'email' => (string) $request->query('email', '')]);
    }

    public function store(ResetPasswordRequest $request, AccessAudit $audit): RedirectResponse
    {
        $data = $request->validated();

        $resetUser = null;
        $status = Password::reset(['email' => $data['email'], 'token' => $data['token'], 'password' => $data['password'], 'password_confirmation' => $data['password']] + self::CONDITIONS,
            function (User $user, string $password) use (&$resetUser): void {
                DB::transaction(function () use ($user, $password): void {
                    $user->forceFill(['password' => $password, 'remember_token' => Str::random(60), 'must_change_password' => false, 'temp_password_expires_at' => null, 'password_changed_at' => now()])->save();
                    $user->tokens()->delete();
                    DB::table('sessions')->where('user_id', $user->getKey())->delete();
                });
                $resetUser = $user;
                event(new PasswordReset($user));
            });

        if ($status !== Password::PASSWORD_RESET || $resetUser === null) {
            throw ValidationException::withMessages(['email' => 'This reset link is invalid or has expired. Ask for a new one.']);
        }

        if ($resetUser->company_id !== null) {
            $audit->log('password_reset_completed', $resetUser->getMorphClass(), $resetUser->id, null, [], $resetUser->company_id);
        }

        return redirect()->route('login')->with('success', 'Your password was changed. Sign in with the new one.');
    }
}
