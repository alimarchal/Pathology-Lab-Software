<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Services\Access\TwoFactorService;
use App\Support\Qr\QrRenderer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;

/** Optional TOTP second factor for the signed-in user. The secret and recovery codes are shown once, via flash. */
class TwoFactorController extends Controller
{
    public function __construct(private readonly TwoFactorService $twoFactor) {}

    public function show(Request $request): Response
    {
        return Inertia::render('Account/TwoFactor', ['enabled' => $request->user()->hasTwoFactorEnabled(), 'pending' => $request->user()->two_factor_secret !== null && ! $request->user()->hasTwoFactorEnabled()]);
    }

    public function begin(Request $request): RedirectResponse
    {
        $setup = $this->twoFactor->begin($request->user());

        // the scan-me image is drawn server side (no JS QR library, nothing leaves the lab network)
        return back()->with('two_factor', $setup + ['uri' => $setup['otpauth_uri'], 'qr' => (new QrRenderer(['ecc' => 'M']))->make((string) $setup['otpauth_uri'])->dataUri()]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:12']]);

        return back()->with('recovery_codes', $this->twoFactor->confirm($request->user(), $data['code']))->with('success', 'Two-factor authentication is on.');
    }

    public function disable(Request $request): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', 'string']]);

        if (! Hash::check($data['password'], $request->user()->password)) {
            return back()->withErrors(['password' => 'The password is incorrect.']);
        }

        $this->twoFactor->disable($request->user());

        return back()->with('success', 'Two-factor authentication is off.');
    }
}
