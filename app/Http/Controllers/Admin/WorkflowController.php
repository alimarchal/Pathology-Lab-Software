<?php

namespace App\Http\Controllers\Admin;

use App\Models\Lab\Department;
use App\Models\Lab\DepartmentWorkflowSetting;
use App\Services\Results\WorkflowResolver;
use App\Support\Rbac\PermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Department workflow: which permission enters / verifies / approves, critical-call rule, release-on-payment, auto-verify rules. One company-wide row per department. */
class WorkflowController extends AdminController
{
    public function index(): JsonResponse
    {
        $depts = Department::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name']);
        $rows = DepartmentWorkflowSetting::allBranches()->whereNull('branch_id')->get()->keyBy('department_id');

        return response()->json(['data' => $depts->map(function ($d) use ($rows) {
            $r = $rows->get($d->id);

            return ['department_id' => $d->id, 'code' => $d->code, 'name' => $d->name, 'customised' => $r !== null] + ($r === null ? WorkflowResolver::DEFAULTS + ['release_requires_payment' => true] : [
                'enter_permission' => $r->enter_permission, 'verify_permission' => $r->verify_permission, 'approve_permission' => $r->approve_permission,
                'requires_verification' => (bool) $r->requires_verification, 'allow_self_verification' => (bool) $r->allow_self_verification, 'critical_call_required' => (bool) $r->critical_call_required,
                'release_requires_payment' => (bool) $r->release_requires_payment, 'auto_verify_enabled' => (bool) $r->auto_verify_enabled, 'auto_verify_rules' => $r->auto_verify_rules ?: (object) [],
            ]);
        })->values(), 'permissions' => [
            'enter' => ['results.enter', 'imaging.enter'], 'verify' => ['results.verify', 'imaging.verify'], 'approve' => ['results.approve', 'imaging.approve'],
        ], 'catalogue' => collect(PermissionCatalog::MODULES['results'])->map(fn ($a) => "results.{$a}")->values()]);
    }

    public function update(Request $request, string $department): JsonResponse
    {
        $dept = Department::query()->findOrFail($department);
        $perm = ['required', 'string', 'regex:/^[a-z_]+\.[a-z_]+$/', Rule::in(PermissionCatalog::all())];
        $d = $request->validate([
            'enter_permission' => $perm, 'verify_permission' => $perm, 'approve_permission' => $perm,
            'requires_verification' => ['required', 'boolean'], 'allow_self_verification' => ['required', 'boolean'], 'critical_call_required' => ['required', 'boolean'],
            'release_requires_payment' => ['required', 'boolean'], 'auto_verify_enabled' => ['required', 'boolean'],
            'auto_verify_rules' => ['nullable', 'array'], 'auto_verify_rules.normal_only' => ['sometimes', 'boolean'], 'auto_verify_rules.analyzer_only' => ['sometimes', 'boolean'],
            'auto_verify_rules.no_delta_flag' => ['sometimes', 'boolean'], 'auto_verify_rules.max_age_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:36500'],
        ]);

        $rules = $d['auto_verify_rules'] ?? [];
        if ($d['auto_verify_enabled'] && ! $d['requires_verification']) {
            throw ValidationException::withMessages(['auto_verify_enabled' => ['Auto-verification needs the verification step to be on.']]);
        }
        if ($d['auto_verify_enabled'] && $rules === []) {
            $rules = ['normal_only' => true, 'analyzer_only' => true, 'no_delta_flag' => true];
        }

        // company-wide row (branch_id NULL): written with the query builder because the model would stamp the current branch
        $payload = collect($d)->except('auto_verify_rules')->all() + ['auto_verify_rules' => json_encode((object) $rules), 'updated_at' => now()];
        $existing = DB::table('department_workflow_settings')->where('company_id', $this->companyId())->whereNull('branch_id')->where('department_id', $dept->id)->first();

        if ($existing) {
            DB::table('department_workflow_settings')->forCompany()->where('id', $existing->id)->update($payload);
            $id = $existing->id;
        } else {
            $id = Str::uuid7()->toString();
            DB::table('department_workflow_settings')->insert($payload + ['id' => $id, 'company_id' => $this->companyId(), 'department_id' => $dept->id, 'branch_id' => null, 'created_at' => now()]);
        }
        $this->auditAction('workflow_changed', 'department_workflow_setting', $id, null, ['department' => $dept->code] + collect($d)->except('auto_verify_rules')->all());

        return $this->ok('Workflow saved.', ['department_id' => $dept->id, 'id' => $id]);
    }

    /** Back to stock defaults (removes the company-wide override). */
    public function reset(string $department): JsonResponse
    {
        $dept = Department::query()->findOrFail($department);
        DB::table('department_workflow_settings')->where('company_id', $this->companyId())->whereNull('branch_id')->where('department_id', $dept->id)->delete();
        $this->auditAction('workflow_reset', 'department', $dept->id);

        return $this->ok('Workflow reset to defaults.');
    }
}
