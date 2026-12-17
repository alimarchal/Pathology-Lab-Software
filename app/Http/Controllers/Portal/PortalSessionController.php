<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Order\Order;
use App\Models\Party\Patient;
use App\Models\Party\PatientPortalAccount;
use App\Models\Result\Report;
use App\Services\Access\CredentialVerifier;
use App\Services\Access\TwoFactorService;
use App\Services\AuditLogger;
use App\Services\PatientPortalService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Patient portal: session login for patient accounts only; the data layer (PortalPatientScope) limits every query to their own records. */
class PortalSessionController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Portal/Login');
    }

    public function store(Request $request, CredentialVerifier $verifier, PatientPortalService $portal, TwoFactorService $twoFactor, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['login' => ['required', 'string', 'max:255'], 'password' => ['required', 'string', 'max:1000'], 'otp' => ['nullable', 'string', 'max:20']]);
        $user = $verifier->verify($request, $data['login'], $data['password'], 'patient', 'portal');

        $account = app(CurrentTenant::class)->withoutTenancy(fn () => PatientPortalAccount::query()->where('user_id', $user->getKey())->where('is_active', true)->first());

        if ($account === null) {
            throw ValidationException::withMessages(['login' => __('auth.failed')]);
        }

        if ($portal->temporaryPasswordExpired($account)) {
            throw ValidationException::withMessages(['login' => 'Your temporary password has expired. Ask the lab for a new one.']);
        }

        if ($user->hasTwoFactorEnabled() && ! $twoFactor->check($user, (string) ($data['otp'] ?? ''))) {
            throw ValidationException::withMessages(['otp' => 'A valid two-factor code is required.']);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->saveQuietly();
        $audit->custom($user->company_id, null, 'login', $user->getMorphClass(), $user->id, null, ['portal' => true]);

        return redirect()->intended(route('portal.home'));
    }

    public function home(Request $request): Response
    {
        $patientId = app(CurrentTenant::class)->portalPatientId();
        abort_if($patientId === null, 403);

        $patient = Patient::query()->whereKey($patientId)->firstOrFail(['id', 'name', 'mrn']);

        return Inertia::render('Portal/Home', [
            'patient' => ['name' => $patient->name, 'mrn' => $patient->mrn],
            'orders' => Order::query()->orderByDesc('ordered_at')->limit(50)->get(['id', 'order_no', 'ordered_at', 'status'])
                ->map(fn ($o) => ['id' => $o->id, 'order_no' => $o->order_no, 'ordered_at' => $o->ordered_at?->toIso8601String(), 'status' => $o->status]),
            // only reports the lab has released
            'reports' => Report::query()->whereNotNull('released_at')->orderByDesc('released_at')->limit(50)->get(['id', 'order_id', 'report_no', 'status', 'version', 'released_at'])
                ->map(fn ($r) => ['id' => $r->id, 'order_id' => $r->order_id, 'report_no' => $r->report_no, 'status' => $r->status, 'version' => $r->version, 'released_at' => $r->released_at?->toIso8601String()]),
        ]);
    }

    public function destroy(Request $request, AuditLogger $audit): RedirectResponse
    {
        $user = $request->user();

        if ($user?->company_id !== null) {
            $audit->custom($user->company_id, null, 'logout', $user->getMorphClass(), $user->id, null, ['portal' => true]);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('portal.login');
    }
}
