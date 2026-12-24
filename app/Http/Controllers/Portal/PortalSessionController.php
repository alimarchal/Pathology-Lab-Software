<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Billing\Invoice;
use App\Models\Company;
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
use Illuminate\Support\Carbon;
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

        try {
            $user = $verifier->verify($request, $portal->usernameFrom($data['login']), $data['password'], 'patient', 'portal');
        } catch (ValidationException $e) {
            // the page translates codes ("portal.err.<name>|<number>"), so the patient reads Urdu or English whatever the server language is
            $first = (string) ($e->errors()['login'][0] ?? '');
            $throttled = $e->status === 429;

            preg_match('/\d+/', $first, $m);

            throw ValidationException::withMessages(['login' => $throttled ? 'portal.err.throttle|'.max(1, (int) ceil(((int) ($m[0] ?? 60)) / 60)) : 'portal.err.failed'])->status($e->status);
        }

        $account = app(CurrentTenant::class)->withoutTenancy(fn () => PatientPortalAccount::query()->where('user_id', $user->getKey())->where('is_active', true)->first());

        if ($account === null) {
            throw ValidationException::withMessages(['login' => 'portal.err.failed']);
        }

        if ($portal->isLocked($account)) {
            $access->log('portal_login_locked', $user->getMorphClass(), $user->id, null, ['portal' => true], $user->company_id);

            throw ValidationException::withMessages(['login' => 'portal.err.locked|'.max(1, (int) ceil(now()->diffInMinutes($account->locked_until, false)))])->status(423);
        }

        if ($portal->temporaryPasswordExpired($account)) {
            $portal->destroyTemporaryPassword($account);

            throw ValidationException::withMessages(['login' => 'portal.err.expired']);
        }

        // first sign-in with the printed temporary password: prove you are the patient (date of birth or last 4 phone digits)
        if ($account->must_change_password && ($account->last_login_at === null || $portal->forcesChange((string) $account->company_id))) {
            $patient = app(CurrentTenant::class)->withoutTenancy(fn () => Patient::query()->withoutGlobalScopes()->find($account->patient_id));
            $second = trim((string) ($data['second_check'] ?? ''));

            if ($second === '') {
                throw ValidationException::withMessages(['second_check' => 'portal.err.second_needed']);
            }
            if ($patient === null || ! $portal->secondCheckPasses($patient, $second)) {
                $locked = $portal->recordSecondCheckFailure($account);
                $access->log($locked ? 'portal_login_locked' : 'portal_second_check_failed', $user->getMorphClass(), $user->id, null, ['portal' => true], $user->company_id);

                throw ValidationException::withMessages(['second_check' => 'portal.err.second_wrong']);
            }
        }

        if ($user->hasTwoFactorEnabled() && ! $twoFactor->check($user, (string) ($data['otp'] ?? ''))) {
            throw ValidationException::withMessages(['otp' => 'portal.err.otp']);
        }

        // ONE session per account: the slot is taken atomically, so two simultaneous sign-ins cannot both win
        $token = $portal->claimSession($account);
        if ($token === null) {
            $access->log('portal_login_refused_active_session', $user->getMorphClass(), $user->id, null, ['portal' => true], $user->company_id);

            throw ValidationException::withMessages(['login' => 'portal.err.in_use|'.$this->minutesUntilFree($portal, $account)])->status(409);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('portal_session_token', $token);
        $user->forceFill(['last_login_at' => now()])->saveQuietly();
        $audit->custom($user->company_id, null, 'login', $user->getMorphClass(), $user->id, null, ['portal' => true]);

        return redirect()->intended(route('portal.home'));
    }

    /** When the single-session slot frees by itself: the other device's last activity plus the idle window. */
    private function minutesUntilFree(PatientPortalService $portal, PatientPortalAccount $account): int
    {
        $seen = app(CurrentTenant::class)->withoutTenancy(fn () => PatientPortalAccount::query()->whereKey($account->getKey())->value('session_seen_at'));
        $free = $seen === null ? now() : Carbon::parse($seen)->addMinutes((int) config('lab.portal_idle_minutes', 15));

        return max(1, (int) ceil(now()->diffInMinutes($free, false)));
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
            'lab' => $this->labName(),
            'reports' => $this->reports(),
        ]);
    }

    /**
     * Reports the lab has released, the latest visit first; an older version is left out once its replacement is released.
     *
     * @return list<array<string, mixed>>
     */
    private function reports(): array
    {
        $rows = Report::query()->whereNotNull('released_at')->whereIn('status', ['final', 'superseded'])->with('order:id,order_no,ordered_at')->orderByDesc('released_at')->limit(200)
            ->get(['id', 'company_id', 'order_id', 'report_no', 'status', 'version', 'released_at', 'group_key', 'group_label']);
        $current = $rows->where('status', 'final')->map(fn (Report $r) => $r->order_id.'|'.$r->group_key)->flip();

        return $rows->reject(fn (Report $r) => $r->status !== 'final' && $current->has($r->order_id.'|'.$r->group_key))
            ->sort(fn (Report $a, Report $b) => [$b->order?->ordered_at, $b->released_at, $a->report_no] <=> [$a->order?->ordered_at, $a->released_at, $b->report_no])->take(100)
            ->map(fn (Report $r) => ['id' => $r->id, 'order_id' => $r->order_id, 'order_no' => $r->order?->order_no, 'report_no' => $r->report_no, 'label' => $r->group_label, 'status' => $r->status, 'version' => $r->version,
                'visited_at' => $r->order?->ordered_at?->toIso8601String(), 'released_at' => $r->released_at?->toIso8601String()])->values()->all();
    }

    private function labName(): string
    {
        return (string) Company::query()->whereKey(app(CurrentTenant::class)->companyId())->value('name');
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
