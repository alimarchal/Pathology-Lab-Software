<?php

namespace App\Http\Controllers\Insurance;

use App\Http\Controllers\Lab\LabController;
use App\Models\Insurance\InsurancePolicy;
use App\Models\Insurance\PatientCoverage;
use App\Models\Party\Patient;
use App\Services\Insurance\CoverageService;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** A patient's insurance: the coverages they hold (policy + member), adding one inline at the counter, and the manual eligibility check. */
class CoverageController extends LabController
{
    public function __construct(private readonly CoverageService $coverages, private readonly CurrentTenant $tenant) {}

    /** Coverages of one patient with the state the counter needs: usable today?, remaining limit, last check. */
    public function forPatient(Request $request, string $patient): JsonResponse
    {
        $p = Patient::query()->findOrFail($patient);
        $today = now()->toDateString();
        $ids = DB::table('patient_coverages')->where('company_id', $p->company_id)->where('patient_id', $p->id)->orderByDesc('is_primary')->orderByDesc('valid_to')->pluck('id');

        $rows = [];
        foreach ($ids as $id) {
            $c = $this->coverages->load($id);
            $why = $this->coverages->unusableReason($c, $today, $p->id);
            $limits = $this->coverages->limits($c);
            $rows[] = [
                'id' => $c->coverage_id, 'insurer' => $c->insurer_name, 'plan' => $c->plan_name, 'panel' => $c->panel_name, 'policy_no' => $c->policy_no, 'member_no' => $c->member_no, 'relationship' => $c->relationship,
                'valid_from' => substr((string) $c->c_from, 0, 10), 'valid_to' => substr((string) $c->c_to, 0, 10), 'status' => $c->c_status, 'usable' => $why === null, 'unusable_reason' => $why[1] ?? null, 'unusable_code' => $why[0] ?? null,
                'remaining_limit' => $limits['smallest'] === null ? null : Money::fmt($limits['smallest']), 'member_limit' => $limits['member_limit'] === null ? null : Money::fmt($limits['member_limit']),
                'last_check' => $this->coverages->lastVerification($c->coverage_id),
            ];
        }

        return response()->json(['data' => $rows]);
    }

    /** Add a coverage for a patient. Without `policy_id` the policy is found by number under the plan, or created from the holder details. */
    public function store(Request $request, string $patient): JsonResponse|RedirectResponse
    {
        $p = Patient::query()->findOrFail($patient);
        $d = $request->validate([
            'policy_id' => ['nullable', 'uuid'], 'plan_id' => ['required_without:policy_id', 'nullable', 'uuid'], 'policy_no' => ['required_without:policy_id', 'nullable', 'string', 'max:60'],
            'holder_name' => ['nullable', 'string', 'max:200'], 'employer_name' => ['nullable', 'string', 'max:200'], 'family_limit' => ['nullable', 'numeric', 'min:0'],
            'member_no' => ['required', 'string', 'max:60'], 'relationship' => ['required', 'in:self,spouse,child,parent,sibling,other'], 'employee_id' => ['nullable', 'string', 'max:60'],
            'valid_from' => ['required', 'date'], 'valid_to' => ['required', 'date', 'after_or_equal:valid_from'],
            'copay_type' => ['nullable', 'in:none,percent,fixed'], 'copay_value' => ['nullable', 'numeric', 'min:0', 'max:99999999', 'required_with:copay_type'], 'annual_limit' => ['nullable', 'numeric', 'min:0'], 'is_primary' => ['sometimes', 'boolean'], 'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        if (($d['copay_type'] ?? null) === 'percent' && (float) $d['copay_value'] > 100) {
            abort(422, 'A percentage copay cannot be more than 100.');
        }

        $c = DB::transaction(function () use ($d, $p, $request) {
            $company = $p->company_id;
            if (! empty($d['policy_id'])) {
                $policy = InsurancePolicy::query()->findOrFail($d['policy_id']);
            } else {
                DB::table('insurance_plans')->where('company_id', $company)->where('id', $d['plan_id'])->whereNull('deleted_at')->first() ?? abort(422, 'Unknown plan.');
                $policy = InsurancePolicy::query()->where('plan_id', $d['plan_id'])->whereRaw('lower(policy_no) = ?', [mb_strtolower($d['policy_no'])])->first()
                    ?? InsurancePolicy::query()->create(['plan_id' => $d['plan_id'], 'policy_no' => $d['policy_no'], 'holder_name' => $d['holder_name'] ?? $p->name, 'employer_name' => $d['employer_name'] ?? null,
                        'valid_from' => $d['valid_from'], 'valid_to' => $d['valid_to'], 'family_limit' => $d['family_limit'] ?? null]);
            }
            if (DB::table('patient_coverages')->where('company_id', $company)->where('policy_id', $policy->id)->whereRaw('lower(member_no) = ?', [mb_strtolower($d['member_no'])])->whereIn('status', ['active', 'suspended'])->exists()) {
                abort(422, 'This member number is already on this policy.');
            }
            if (! empty($d['is_primary'])) {
                DB::table('patient_coverages')->where('company_id', $company)->where('patient_id', $p->id)->update(['is_primary' => false]);
            }

            return PatientCoverage::query()->create([
                'patient_id' => $p->id, 'policy_id' => $policy->id, 'member_no' => $d['member_no'], 'relationship' => $d['relationship'], 'employee_id' => $d['employee_id'] ?? null, 'valid_from' => $d['valid_from'], 'valid_to' => $d['valid_to'],
                'copay_type' => $d['copay_type'] ?? null, 'copay_value' => $d['copay_value'] ?? null, 'annual_limit' => $d['annual_limit'] ?? null, 'is_primary' => $d['is_primary'] ?? true, 'notes' => $d['notes'] ?? null, 'created_by' => $request->user()->getKey(),
            ]);
        });

        return $this->done($request, 'Coverage added.', ['id' => $c->id], 201);
    }

    public function update(Request $request, string $coverage): JsonResponse|RedirectResponse
    {
        $c = PatientCoverage::query()->findOrFail($coverage);
        $d = $request->validate([
            'valid_from' => ['sometimes', 'date'], 'valid_to' => ['sometimes', 'date'], 'status' => ['sometimes', 'in:active,suspended,terminated'], 'relationship' => ['sometimes', 'in:self,spouse,child,parent,sibling,other'],
            'copay_type' => ['nullable', 'in:none,percent,fixed'], 'copay_value' => ['nullable', 'numeric', 'min:0', 'max:99999999'], 'annual_limit' => ['nullable', 'numeric', 'min:0'], 'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $c->update($d);

        return $this->done($request, 'Saved.', $c->refresh()->toArray());
    }

    /** Record that somebody checked this member with the insurer (phone / portal / letter). Needs insurance.verify. */
    public function verify(Request $request, string $coverage): JsonResponse|RedirectResponse
    {
        $c = PatientCoverage::query()->findOrFail($coverage);
        $d = $request->validate(['method' => ['nullable', 'in:manual,phone,portal,email'], 'result' => ['required', 'in:active,inactive,not_found,limit_reached'], 'reference' => ['nullable', 'string', 'max:100'],
            'reported_limit_remaining' => ['nullable', 'numeric', 'min:0'], 'notes' => ['nullable', 'string', 'max:1000']]);
        $v = $this->coverages->verify($c, $d, $request->user());

        return $this->done($request, 'Check recorded.', ['id' => $v->id, 'coverage_status' => $c->refresh()->status], 201);
    }

    /** The future online check. With no gateway configured this only says so. */
    public function checkOnline(Request $request, string $coverage): JsonResponse
    {
        return response()->json(['data' => $this->coverages->checkOnline(PatientCoverage::query()->findOrFail($coverage))]);
    }
}
