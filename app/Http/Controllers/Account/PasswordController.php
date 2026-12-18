<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Models\Party\PatientPortalAccount;
use App\Services\Access\AccessAudit;
use App\Services\Access\PasswordState;
use App\Services\PatientPortalService;
use App\Support\Access\NavBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/** Change own password (voluntary, or forced after a temporary one). Serves staff (/account/password) and patients (/portal/password). */
class PasswordController extends Controller
{
    public function edit(Request $request, PasswordState $state): Response
    {
        return Inertia::render($request->user()->isPortalUser() ? 'Portal/ChangePassword' : 'Account/ChangePassword', [
            'forced' => $state->pending($request->user()) !== null,
            'rules' => ['min_length' => (int) config('access.password.min_length'), 'mixed_case' => true, 'numbers' => true],
        ]);
    }

    public function update(Request $request, PatientPortalService $portal, AccessAudit $audit): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password'],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', Password::defaults()],
        ]);

        DB::transaction(function () use ($user, $data, $portal, $audit): void {
            if ($user->isPortalUser()) {
                $account = PatientPortalAccount::query()->where('user_id', $user->getKey())->firstOrFail();
                $portal->completePasswordChange($account, $data['password']);
                $user->refresh();
            } else {
                $user->forceFill(['password' => $data['password'], 'must_change_password' => false, 'temp_password_expires_at' => null])->save();
            }

            $user->forceFill(['password_changed_at' => now()])->saveQuietly();
            $user->tokens()->delete();   // API tokens issued under the old password stop working
            $audit->log('password_changed', $user->getMorphClass(), $user->id, null, [], $user->company_id);
        });

        // keep THIS session signed in, end every other one
        $request->session()->put('password_hash_'.Auth::getDefaultDriver(), $user->getAuthPassword());
        DB::table('sessions')->where('user_id', $user->getKey())->where('id', '!=', $request->session()->getId())->delete();
        $request->session()->regenerate();

        if (! $user->isPortalUser() && $request->input('from') === 'account-settings') {
            return redirect()->route('account.settings')->with('success', 'Password changed.');
        }

        return redirect()->to($user->isPortalUser() ? route('portal.home') : app(NavBuilder::class)->landing($user)['href'])->with('success', 'Password changed.');
    }
}
