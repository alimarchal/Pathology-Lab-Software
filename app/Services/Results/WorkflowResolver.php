<?php

namespace App\Services\Results;

use App\Support\Lab\LabSettings;
use Illuminate\Support\Facades\DB;

/**
 * Who may enter / verify / approve in a department, resolved with ONE query: a branch row overrides the company-wide row, no row = stock defaults.
 * Self-approval of the final sign-off is a separate company setting (`results.allow_self_approval`).
 */
class WorkflowResolver
{
    public const DEFAULTS = [
        'enter_permission' => 'results.enter', 'verify_permission' => 'results.verify', 'approve_permission' => 'results.approve',
        'requires_verification' => true, 'allow_self_verification' => false, 'critical_call_required' => true,
        'auto_verify_enabled' => false, 'auto_verify_rules' => [],
    ];

    /**
     * @param  list<string>  $departmentIds
     * @return array<string, array<string, mixed>> department_id => settings
     */
    public function forDepartments(string $companyId, ?string $branchId, array $departmentIds): array
    {
        $rows = $departmentIds === [] ? collect() : DB::table('department_workflow_settings')->where('company_id', $companyId)->whereIn('department_id', $departmentIds)
            ->where(fn ($q) => $q->whereNull('branch_id')->when($branchId, fn ($w) => $w->orWhere('branch_id', $branchId)))->get();

        $out = [];
        foreach ($departmentIds as $id) {
            $row = $rows->where('department_id', $id)->sortByDesc(fn ($r) => $r->branch_id === null ? 0 : 1)->first();
            $out[$id] = $row === null ? self::DEFAULTS : [
                'enter_permission' => $row->enter_permission, 'verify_permission' => $row->verify_permission, 'approve_permission' => $row->approve_permission,
                'requires_verification' => (bool) $row->requires_verification, 'allow_self_verification' => (bool) $row->allow_self_verification,
                'critical_call_required' => (bool) $row->critical_call_required, 'auto_verify_enabled' => (bool) $row->auto_verify_enabled,
                'auto_verify_rules' => json_decode((string) $row->auto_verify_rules, true) ?: [],
            ];
        }

        return $out;
    }

    public static function allowSelfApproval(): bool
    {
        return (bool) LabSettings::get('results.allow_self_approval', false);
    }
}
