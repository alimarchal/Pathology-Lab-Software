<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Party\Patient;
use App\Models\Party\PatientPortalAccount;
use App\Models\User;
use App\Services\PatientPortalService;
use App\Services\Reports\ReportAudit;
use App\Support\Tenancy\CurrentTenant;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Staff side of the patient portal: issue a login, reset it, switch it off, release a stuck session, lift a lockout. The temporary password is returned in the
 * response (it is also printed on the patient's reports; stored encrypted only while unused, never written to the audit log); the patient must change it at first sign-in.
 */
class PortalAccountController extends Controller
{
    public function __construct(private readonly PatientPortalService $portal, private readonly ReportAudit $audit) {}

    public function show(string $patient): JsonResponse
    {
        $p = Patient::query()->findOrFail($patient);

        return response()->json(['data' => $this->state($p, PatientPortalAccount::query()->where('patient_id', $p->getKey())->first())]);
    }

    public function issue(Request $request, string $patient): JsonResponse
    {
        $p = Patient::query()->findOrFail($patient);

        try {
            $out = $this->portal->issue($p, $request->user());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'portal_account_exists'], 409);
        }

        $this->audit->custom((string) $p->company_id, null, 'portal_account_issued', $p->getMorphClass(), (string) $p->getKey());

        return response()->json(['data' => $this->state($p, $out['account']) + ['username' => $out['user']->email], 'login' => $this->portal->loginCode($out['user']), 'temp_password' => $out['temp_password']], 201);
    }

    public function reset(Request $request, string $patient): JsonResponse
    {
        $p = Patient::query()->findOrFail($patient);
        $account = PatientPortalAccount::query()->where('patient_id', $p->getKey())->firstOrFail();
        $password = $this->portal->resetPassword($account);
        $this->audit->custom((string) $p->company_id, null, 'portal_password_reset', $p->getMorphClass(), (string) $p->getKey());

        return response()->json(['data' => $this->state($p, $account->refresh()), 'login' => $this->portal->loginCode(app(CurrentTenant::class)->withoutTenancy(fn () => User::query()->findOrFail($account->user_id))), 'temp_password' => $password]);
    }

    public function toggle(Request $request, string $patient): JsonResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $p = Patient::query()->findOrFail($patient);
        $account = PatientPortalAccount::query()->where('patient_id', $p->getKey())->firstOrFail();
        $account->forceFill(['is_active' => (bool) $data['active']])->save();
        app(CurrentTenant::class)->withoutTenancy(fn () => User::query()->whereKey($account->user_id)->update(['is_active' => (bool) $data['active']]));
        $this->audit->custom((string) $p->company_id, null, $data['active'] ? 'portal_account_enabled' : 'portal_account_disabled', $p->getMorphClass(), (string) $p->getKey());

        return response()->json(['data' => $this->state($p, $account->refresh())]);
    }

    /** Staff force-release of a patient's session (the patient is signed out on their next request and may sign in again). */
    public function releaseSession(Request $request, string $patient): JsonResponse
    {
        $p = Patient::query()->findOrFail($patient);
        $account = PatientPortalAccount::query()->where('patient_id', $p->getKey())->firstOrFail();
        $this->portal->releaseSession($account);
        $this->audit->custom((string) $p->company_id, null, 'portal_session_released', $p->getMorphClass(), (string) $p->getKey(), null, ['by' => $request->user()->getKey()]);

        return response()->json(['data' => $this->state($p, $account->refresh())]);
    }

    /** Lift a lockout caused by wrong second checks. */
    public function unlock(Request $request, string $patient): JsonResponse
    {
        $p = Patient::query()->findOrFail($patient);
        $account = PatientPortalAccount::query()->where('patient_id', $p->getKey())->firstOrFail();
        $account->forceFill(['locked_until' => null, 'second_check_failures' => 0])->save();
        $this->audit->custom((string) $p->company_id, null, 'portal_account_unlocked', $p->getMorphClass(), (string) $p->getKey(), null, ['by' => $request->user()->getKey()]);

        return response()->json(['data' => $this->state($p, $account->refresh())]);
    }

    /** @return array<string, mixed> */
    private function state(Patient $p, ?PatientPortalAccount $a): array
    {
        return [
            'patient_id' => $p->id, 'has_account' => $a !== null, 'is_active' => $a?->is_active, 'must_change_password' => $a?->must_change_password,
            'temp_password_expires_at' => $a?->temp_password_expires_at?->toIso8601String(), 'temp_password_expired' => $a ? $this->portal->temporaryPasswordExpired($a) : null,
            'session_active' => $a?->session_seen_at !== null && $a->session_seen_at->gt(now()->subMinutes((int) config('lab.portal_idle_minutes', 15))), 'locked_until' => $a?->locked_until?->isFuture() ? $a->locked_until->toIso8601String() : null,
        ];
    }
}
