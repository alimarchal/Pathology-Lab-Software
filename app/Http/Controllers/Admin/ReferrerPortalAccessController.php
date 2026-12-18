<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Party\Referrer;
use App\Models\Party\ReferrerPortalAccount;
use App\Services\Referrer\ReferrerPortalQueries;
use App\Services\Referrer\ReferrerPortalService;
use App\Services\Reports\ReportAudit;
use App\Support\Tenancy\CurrentTenant;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Staff side of the referring-doctor portal (permission referrers.portal_manage): issue a login, reset its password, switch it off / on, release a stuck
 * session, lift a lockout. The temporary password is returned ONCE in the response of issue / reset (never stored in readable form, never written to the
 * audit log); the doctor must replace it at first sign-in. Every action is audited.
 */
class ReferrerPortalAccessController extends Controller
{
    public function __construct(private readonly ReferrerPortalService $portal, private readonly ReportAudit $audit) {}

    public function show(string $referrer): JsonResponse
    {
        $r = Referrer::query()->findOrFail($referrer);

        return response()->json(['data' => $this->portal->state($r, $this->account($r))]);
    }

    public function issue(Request $request, string $referrer): JsonResponse
    {
        $r = Referrer::query()->findOrFail($referrer);

        try {
            $out = $this->portal->issue($r, $request->user());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => str_contains($e->getMessage(), 'already') ? 'doctor_account_exists' : 'doctor_not_eligible'], str_contains($e->getMessage(), 'already') ? 409 : 422);
        }

        $this->log($r, 'doctor_portal_issued', $request);

        return response()->json(['data' => $this->portal->state($r, $out['account']), 'username' => $out['login'], 'temp_password' => $out['temp_password']], 201);
    }

    public function reset(Request $request, string $referrer): JsonResponse
    {
        $r = Referrer::query()->findOrFail($referrer);
        $account = $this->account($r);
        abort_if($account === null, 404);
        abort_unless($account->is_active, 422, 'Switch the login on before resetting its password.');
        $password = $this->portal->resetPassword($account);
        $this->log($r, 'doctor_portal_password_reset', $request);

        return response()->json(['data' => $this->portal->state($r, $account->refresh()), 'temp_password' => $password]);
    }

    public function toggle(Request $request, string $referrer): JsonResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $r = Referrer::query()->findOrFail($referrer);
        $account = $this->account($r);
        abort_if($account === null, 404);
        $this->portal->setActive($account, (bool) $data['active']);
        $this->log($r, $data['active'] ? 'doctor_portal_enabled' : 'doctor_portal_disabled', $request);

        return response()->json(['data' => $this->portal->state($r, $account->refresh())]);
    }

    public function releaseSession(Request $request, string $referrer): JsonResponse
    {
        $r = Referrer::query()->findOrFail($referrer);
        $account = $this->account($r);
        abort_if($account === null, 404);
        $this->portal->releaseSession($account);
        $this->log($r, 'doctor_portal_session_released', $request);

        return response()->json(['data' => $this->portal->state($r, $account->refresh())]);
    }

    public function unlock(Request $request, string $referrer): JsonResponse
    {
        $r = Referrer::query()->findOrFail($referrer);
        $account = $this->account($r);
        abort_if($account === null, 404);
        $this->portal->unlock($account);
        $this->log($r, 'doctor_portal_unlocked', $request);

        return response()->json(['data' => $this->portal->state($r, $account->refresh())]);
    }

    /** Company default for "may the referring doctor open reports?" (a patient can still say allow / deny for themselves). */
    public function settings(ReferrerPortalQueries $queries): JsonResponse
    {
        return response()->json(['data' => ['reports_default' => $queries->reportsDefault((string) app(CurrentTenant::class)->companyId())]]);
    }

    public function updateSettings(Request $request, ReferrerPortalQueries $queries): JsonResponse
    {
        $data = $request->validate(['reports_default' => ['required', 'in:allow,deny']]);
        $company = (string) app(CurrentTenant::class)->companyId();
        $queries->setReportsDefault($company, $data['reports_default']);
        $this->audit->custom($company, null, 'doctor_portal_default_changed', 'settings', $company, null, ['reports_default' => $data['reports_default']]);

        return $this->settings($queries);
    }

    private function account(Referrer $r): ?ReferrerPortalAccount
    {
        return ReferrerPortalAccount::query()->where('referrer_id', $r->getKey())->first();
    }

    private function log(Referrer $r, string $action, Request $request): void
    {
        $this->audit->custom((string) $r->company_id, null, $action, $r->getMorphClass(), (string) $r->getKey(), null, ['by' => $request->user()->getKey()]);
    }
}
