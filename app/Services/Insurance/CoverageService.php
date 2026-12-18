<?php

namespace App\Services\Insurance;

use App\Exceptions\LabRuleViolation;
use App\Models\Insurance\CoverageVerification;
use App\Models\Insurance\PatientCoverage;
use App\Models\User;
use App\Services\Lab\LabAudit;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A patient's coverage: loading the whole chain (member -> policy -> plan -> panel -> insurer), is it usable on a date, how much limit is left, and the
 * manual eligibility verification record. The optional online check sits behind EligibilityGateway (no real call is ever made by this code base).
 */
class CoverageService
{
    public function __construct(private readonly CurrentTenant $tenant, private readonly LabAudit $audit, private readonly EligibilityGateway $gateway) {}

    /** The full chain of one patient coverage, or null (other company = null, never leaked). */
    public function load(string $coverageId): ?object
    {
        $company = (string) $this->tenant->companyId();

        return DB::table('patient_coverages as pc')
            ->join('insurance_policies as pol', fn ($j) => $j->on('pol.id', '=', 'pc.policy_id')->on('pol.company_id', '=', 'pc.company_id'))
            ->join('insurance_plans as pl', fn ($j) => $j->on('pl.id', '=', 'pol.plan_id')->on('pl.company_id', '=', 'pol.company_id'))
            ->join('insurer_panels as pn', fn ($j) => $j->on('pn.id', '=', 'pl.panel_id')->on('pn.company_id', '=', 'pl.company_id'))
            ->join('insurers as ins', fn ($j) => $j->on('ins.id', '=', 'pn.insurer_id')->on('ins.company_id', '=', 'pn.company_id'))
            ->where('pc.company_id', $company)->where('pc.id', $coverageId)
            ->first([
                'pc.id as coverage_id', 'pc.patient_id', 'pc.member_no', 'pc.relationship', 'pc.valid_from as c_from', 'pc.valid_to as c_to', 'pc.status as c_status',
                'pc.copay_type as c_copay_type', 'pc.copay_value as c_copay_value', 'pc.annual_limit as c_limit',
                'pol.id as policy_id', 'pol.policy_no', 'pol.status as pol_status', 'pol.valid_from as pol_from', 'pol.valid_to as pol_to', 'pol.family_limit',
                'pl.id as plan_id', 'pl.name as plan_name', 'pl.copay_type as pl_copay_type', 'pl.copay_value as pl_copay_value', 'pl.annual_limit as pl_limit', 'pl.per_visit_limit',
                'pl.is_active as pl_active', 'pl.deleted_at as pl_deleted',
                'pn.id as panel_id', 'pn.name as panel_name', 'pn.effective_from', 'pn.effective_to', 'pn.price_list_id', 'pn.discount_percent', 'pn.copay_type as pn_copay_type',
                'pn.copay_value as pn_copay_value', 'pn.copay_cap', 'pn.preauth_policy', 'pn.preauth_threshold', 'pn.credit_period_days', 'pn.submission_window_days',
                'pn.is_active as pn_active', 'pn.deleted_at as pn_deleted',
                'ins.id as insurer_id', 'ins.name as insurer_name', 'ins.kind as insurer_kind', 'ins.is_active as ins_active', 'ins.deleted_at as ins_deleted',
            ]);
    }

    /** Why this coverage cannot be used for a visit on $date (null = usable). A usable coverage may still have no limit left: see limits(). */
    public function unusableReason(object $c, Carbon|string $date, ?string $patientId = null): ?array
    {
        $d = Carbon::parse($date)->toDateString();
        $in = fn ($from, $to) => $d >= substr((string) $from, 0, 10) && ($to === null || $d <= substr((string) $to, 0, 10));

        return match (true) {
            $patientId !== null && $c->patient_id !== $patientId => ['patient_mismatch', 'This coverage belongs to another patient.'],
            $c->c_status !== 'active' => ['coverage_inactive', 'This coverage is '.$c->c_status.'.'],
            $c->pol_status !== 'active' => ['policy_inactive', 'The policy is '.$c->pol_status.'.'],
            $d < substr((string) $c->c_from, 0, 10) => ['coverage_not_started', 'This coverage starts on '.substr((string) $c->c_from, 0, 10).'.'],
            $d > substr((string) $c->c_to, 0, 10) || $d > substr((string) $c->pol_to, 0, 10) => ['coverage_expired', 'This coverage expired on '.min(substr((string) $c->c_to, 0, 10), substr((string) $c->pol_to, 0, 10)).'.'],
            $d < substr((string) $c->pol_from, 0, 10) => ['coverage_not_started', 'The policy starts on '.substr((string) $c->pol_from, 0, 10).'.'],
            ! $c->pl_active || $c->pl_deleted !== null => ['plan_inactive', 'This plan is no longer offered.'],
            ! $c->pn_active || $c->pn_deleted !== null || ! $in($c->effective_from, $c->effective_to) => ['panel_not_effective', 'The panel agreement with '.$c->insurer_name.' is not in force on this date.'],
            ! $c->ins_active || $c->ins_deleted !== null => ['insurer_inactive', $c->insurer_name.' is switched off.'],
            default => null,
        };
    }

    public function assertUsable(object $c, Carbon|string $date, ?string $patientId = null): void
    {
        $why = $this->unusableReason($c, $date, $patientId);
        if ($why !== null) {
            throw new LabRuleViolation($why[1], $why[0], 422, ['coverage_id' => $c->coverage_id]);
        }
    }

    /** Effective copay terms: member override, else plan override, else the panel's. @return array{copay_type: string, copay_value: float, copay_cap: ?int} */
    public function copayTerms(object $c): array
    {
        [$type, $value] = match (true) {
            $c->c_copay_type !== null => [$c->c_copay_type, $c->c_copay_value],
            $c->pl_copay_type !== null => [$c->pl_copay_type, $c->pl_copay_value],
            default => [$c->pn_copay_type, $c->pn_copay_value],
        };

        return ['copay_type' => $type, 'copay_value' => $type === 'fixed' ? Money::cents($value) : (float) $value, 'copay_cap' => $c->copay_cap === null ? null : Money::cents($c->copay_cap)];
    }

    /**
     * What the insurer may still pay for this member, in cents (null = no limit of that kind).
     *
     * @return array{member_limit: ?int, member_used: int, member_remaining: ?int, family_limit: ?int, family_used: int, family_remaining: ?int, per_visit: ?int, smallest: ?int}
     */
    public function limits(object $c, ?string $exceptOrderCoverageId = null): array
    {
        $company = (string) $this->tenant->companyId();
        $used = fn ($q) => Money::cents($q->when($exceptOrderCoverageId, fn ($w) => $w->where('oc.id', '<>', $exceptOrderCoverageId))->sum('oc.insurer_share'));

        $memberLimit = $c->c_limit ?? $c->pl_limit;
        $memberUsed = $used(DB::table('order_coverages as oc')->where('oc.company_id', $company)->where('oc.patient_coverage_id', $c->coverage_id)->where('oc.status', 'active')
            ->whereBetween('oc.service_date', [substr((string) $c->c_from, 0, 10), substr((string) $c->c_to, 0, 10)]));
        $familyUsed = $c->family_limit === null ? 0 : $used(DB::table('order_coverages as oc')->join('patient_coverages as m', fn ($j) => $j->on('m.id', '=', 'oc.patient_coverage_id')->on('m.company_id', '=', 'oc.company_id'))
            ->where('oc.company_id', $company)->where('m.policy_id', $c->policy_id)->where('oc.status', 'active')->whereBetween('oc.service_date', [substr((string) $c->pol_from, 0, 10), substr((string) $c->pol_to, 0, 10)]));

        $member = $memberLimit === null ? null : Money::cents($memberLimit);
        $family = $c->family_limit === null ? null : Money::cents($c->family_limit);
        $memberLeft = $member === null ? null : max(0, $member - $memberUsed);
        $familyLeft = $family === null ? null : max(0, $family - $familyUsed);
        $visit = $c->per_visit_limit === null ? null : Money::cents($c->per_visit_limit);
        $known = array_filter([$memberLeft, $familyLeft, $visit], fn ($v) => $v !== null);

        return ['member_limit' => $member, 'member_used' => $memberUsed, 'member_remaining' => $memberLeft, 'family_limit' => $family, 'family_used' => $familyUsed, 'family_remaining' => $familyLeft,
            'per_visit' => $visit, 'smallest' => $known === [] ? null : min($known)];
    }

    /** Latest verification of a coverage (or null) with a plain "how fresh is it" answer for the counter. @return array<string, mixed>|null */
    public function lastVerification(string $coverageId): ?array
    {
        $row = DB::table('coverage_verifications as v')->join('users as u', 'u.id', '=', 'v.verified_by')->where('v.company_id', $this->tenant->companyId())->where('v.patient_coverage_id', $coverageId)
            ->orderByDesc('v.verified_at')->first(['v.id', 'v.verified_at', 'v.method', 'v.result', 'v.reference', 'v.reported_limit_remaining', 'v.notes', 'u.name as by']);

        return $row === null ? null : (array) $row + ['age_days' => (int) Carbon::parse($row->verified_at)->diffInDays(now())];
    }

    /** Record a manual (or phone / portal) eligibility check: who, when, which reference the insurer gave. */
    public function verify(PatientCoverage $coverage, array $d, User $by): CoverageVerification
    {
        $branch = $this->tenant->branchId() ?? throw new LabRuleViolation('Pick a branch first.', 'branch_required', 409);

        return DB::transaction(function () use ($coverage, $d, $by, $branch) {
            $v = CoverageVerification::query()->create([
                'branch_id' => $branch, 'patient_coverage_id' => $coverage->id, 'verified_by' => $by->getKey(), 'verified_at' => now(), 'method' => $d['method'] ?? 'manual',
                'result' => $d['result'], 'reference' => $d['reference'] ?? null, 'reported_limit_remaining' => $d['reported_limit_remaining'] ?? null, 'notes' => $d['notes'] ?? null,
            ]);

            // an insurer who says "not active" suspends the member until somebody checks again; "active" reactivates a suspended one
            if (in_array($d['result'], ['inactive', 'not_found'], true) && $coverage->status === 'active') {
                $coverage->forceFill(['status' => 'suspended'])->save();
            } elseif ($d['result'] === 'active' && $coverage->status === 'suspended') {
                $coverage->forceFill(['status' => 'active'])->save();
            }

            return $v;
        });
    }

    /** Ask the (future) online gateway. With the stock NullEligibilityGateway this only answers "not configured". @return array<string, mixed> */
    public function checkOnline(PatientCoverage $coverage): array
    {
        return $this->gateway->check($coverage);
    }
}
