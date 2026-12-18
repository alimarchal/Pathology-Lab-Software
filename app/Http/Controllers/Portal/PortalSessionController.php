<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Billing\Invoice;
use App\Models\Order\Order;
use App\Models\Party\Patient;
use App\Models\Party\PatientPortalAccount;
use App\Models\Result\Report;
use App\Services\Access\AccessAudit;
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

    public function store(Request $request, CredentialVerifier $verifier, PatientPortalService $portal, TwoFactorService $twoFactor, AuditLogger $audit, AccessAudit $access): RedirectResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:255'], 'password' => ['required', 'string', 'max:1000'], 'otp' => ['nullable', 'string', 'max:20'],
            'second_check' => ['nullable', 'string', 'max:20'],
        ]);
        $user = $verifier->verify($request, $portal->usernameFrom($data['login']), $data['password'], 'patient', 'portal');

        $account = app(CurrentTenant::class)->withoutTenancy(fn () => PatientPortalAccount::query()->where('user_id', $user->getKey())->where('is_active', true)->first());

        if ($account === null) {
            throw ValidationException::withMessages(['login' => __('auth.failed')]);
        }

        if ($portal->isLocked($account)) {
            $access->log('portal_login_locked', $user->getMorphClass(), $user->id, null, ['portal' => true], $user->company_id);

            throw ValidationException::withMessages(['login' => 'This account is locked after too many wrong checks. Try again in '.max(1, (int) ceil(now()->diffInMinutes($account->locked_until, false))).' minutes or ask the lab.'])->status(423);
        }

        if ($portal->temporaryPasswordExpired($account)) {
            $portal->destroyTemporaryPassword($account);

            throw ValidationException::withMessages(['login' => 'Your temporary password has expired. Ask the lab for a new one.']);
        }

        // first sign-in with the printed temporary password: prove you are the patient (date of birth or last 4 phone digits)
        if ($account->must_change_password) {
            $patient = app(CurrentTenant::class)->withoutTenancy(fn () => Patient::query()->withoutGlobalScopes()->find($account->patient_id));
            $second = trim((string) ($data['second_check'] ?? ''));

            if ($second === '') {
                throw ValidationException::withMessages(['second_check' => 'Enter your date of birth (DD/MM/YYYY) or the last 4 digits of your phone number.']);
            }
            if ($patient === null || ! $portal->secondCheckPasses($patient, $second)) {
                $locked = $portal->recordSecondCheckFailure($account);
                $access->log($locked ? 'portal_login_locked' : 'portal_second_check_failed', $user->getMorphClass(), $user->id, null, ['portal' => true], $user->company_id);

                throw ValidationException::withMessages(['second_check' => 'That does not match our records.']);
            }
        }

        if ($user->hasTwoFactorEnabled() && ! $twoFactor->check($user, (string) ($data['otp'] ?? ''))) {
            throw ValidationException::withMessages(['otp' => 'A valid two-factor code is required.']);
        }

        // ONE session per account: the slot is taken atomically, so two simultaneous sign-ins cannot both win
        $token = $portal->claimSession($account);
        if ($token === null) {
            $access->log('portal_login_refused_active_session', $user->getMorphClass(), $user->id, null, ['portal' => true], $user->company_id);

            throw ValidationException::withMessages(['login' => 'This account is already in use. Sign out on the other device, wait a few minutes, or ask the lab to release it.'])->status(409);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('portal_session_token', $token);
        $user->forceFill(['last_login_at' => now()])->saveQuietly();
        $audit->custom($user->company_id, null, 'login', $user->getMorphClass(), $user->id, null, ['portal' => true]);

        return redirect()->intended(route('portal.home'));
    }

    public function home(Request $request): Response
    {
        $patientId = app(CurrentTenant::class)->portalPatientId();
        abort_if($patientId === null, 403);

        $patient = Patient::query()->whereKey($patientId)->firstOrFail(['id', 'name', 'mrn']);

        // invoices and dues of this patient only (PortalPatientScope on Invoice); void invoices are not shown
        $invoices = Invoice::query()->whereIn('status', ['issued', 'partially_paid', 'paid'])->orderByDesc('issued_at')->limit(50)->get(['id', 'invoice_no', 'issued_at', 'status', 'total', 'amount_paid', 'balance']);

        return Inertia::render('Portal/Home', [
            'patient' => ['name' => $patient->name, 'mrn' => $patient->mrn],
            'invoices' => $invoices->map(fn ($i) => ['id' => $i->id, 'invoice_no' => $i->invoice_no, 'issued_at' => $i->issued_at?->toIso8601String(), 'status' => $i->status, 'total' => $i->total, 'paid' => $i->amount_paid, 'balance' => $i->balance]),
            'dues' => number_format((float) $invoices->whereIn('status', ['issued', 'partially_paid'])->sum('balance'), 2, '.', ''),
            'orders' => Order::query()->orderByDesc('ordered_at')->limit(50)->get(['id', 'order_no', 'ordered_at', 'status'])
                ->map(fn ($o) => ['id' => $o->id, 'order_no' => $o->order_no, 'ordered_at' => $o->ordered_at?->toIso8601String(), 'status' => $o->status]),
            // only reports the lab has released
            'reports' => Report::query()->whereNotNull('released_at')->orderByDesc('released_at')->limit(50)->get(['id', 'order_id', 'report_no', 'status', 'version', 'released_at'])
                ->map(fn ($r) => ['id' => $r->id, 'order_id' => $r->order_id, 'report_no' => $r->report_no, 'status' => $r->status, 'version' => $r->version, 'released_at' => $r->released_at?->toIso8601String()]),
        ]);
    }

    public function destroy(Request $request, AuditLogger $audit, PatientPortalService $portal): RedirectResponse
    {
        $user = $request->user();

        if ($user?->company_id !== null) {
            $audit->custom($user->company_id, null, 'logout', $user->getMorphClass(), $user->id, null, ['portal' => true]);
            $account = app(CurrentTenant::class)->withoutTenancy(fn () => PatientPortalAccount::query()->where('user_id', $user->getKey())->first());
            if ($account !== null && $request->session()->get('portal_session_token') !== null) {
                $portal->releaseSession($account); // only the session that holds the slot may free it
            }
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('portal.login');
    }
}
