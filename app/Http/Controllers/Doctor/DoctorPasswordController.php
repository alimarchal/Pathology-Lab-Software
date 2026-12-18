<?php

namespace App\Http\Controllers\Doctor;

use App\Http\Controllers\Controller;
use App\Models\Party\ReferrerPortalAccount;
use App\Services\Access\AccessAudit;
use App\Services\Access\PasswordState;
use App\Services\Referrer\ReferrerPortalService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/** Forced change of the temporary password at first sign-in, and a voluntary change later. */
class DoctorPasswordController extends Controller
{
    public function edit(Request $request, PasswordState $state): Response
    {
        return Inertia::render('Doctor/ChangePassword', [
            'forced' => $state->pending($request->user()) !== null,
            'rules' => ['min_length' => (int) config('access.password.min_length'), 'mixed_case' => true, 'numbers' => true],
        ]);
    }

    public function update(Request $request, ReferrerPortalService $portal, AccessAudit $audit): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password'],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', Password::defaults()],
        ]);

        DB::transaction(function () use ($user, $data, $portal, $audit): void {
            $portal->completePasswordChange(ReferrerPortalAccount::query()->where('user_id', $user->getKey())->firstOrFail(), $data['password']);
            $user->refresh();
            $user->tokens()->delete();
            $audit->log('password_changed', $user->getMorphClass(), $user->id, null, ['portal' => 'doctor'], $user->company_id);
        });

        // keep THIS session signed in, end every other one, and change the session id (a pre-change id is no longer valid)
        $request->session()->put('password_hash_'.Auth::getDefaultDriver(), $user->getAuthPassword());
        DB::table('sessions')->where('user_id', $user->getKey())->where('id', '!=', $request->session()->getId())->delete();
        $request->session()->regenerate();

        return redirect()->route('doctor.home')->with('success', 'Password changed.');
    }
}
