<?php

namespace App\Services\Results;

use App\Support\Lab\LabSettings;
use Illuminate\Database\Query\Builder;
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
    /** Stock permissions of imaging departments (radiology, ultrasound, X-ray ...): a radiologist signs these and nothing else. */
    public const IMAGING = ['enter_permission' => 'imaging.enter', 'verify_permission' => 'imaging.verify', 'approve_permission' => 'imaging.approve'];

    /** SQL: a department is imaging when flagged (`departments.is_imaging`) or its code starts with RAD. */
    public const IMAGING_SQL = "(d.is_imaging OR upper(d.code) LIKE 'RAD%')";

    /**
     * @param  list<string>  $departmentIds
     * @return array<string, array<string, mixed>> department_id => settings
     */
    public function forDepartments(string $companyId, ?string $branchId, array $departmentIds): array
    {
        if ($departmentIds === []) {
            return [];
        }

        // ONE query: the department (imaging or not) with its company-wide and branch rows
        $rows = DB::table('departments as d')
            ->leftJoin('department_workflow_settings as s', fn ($j) => $j->on('s.department_id', '=', 'd.id')->on('s.company_id', '=', 'd.company_id')
                ->where(fn ($q) => $q->whereNull('s.branch_id')->when($branchId, fn ($w) => $w->orWhere('s.branch_id', $branchId))))
            ->where('d.company_id', $companyId)->whereIn('d.id', $departmentIds)
            ->selectRaw('d.id as department_id, '.self::IMAGING_SQL.' as is_imaging, s.id as sid, s.branch_id, s.enter_permission, s.verify_permission, s.approve_permission, s.requires_verification, s.allow_self_verification, s.critical_call_required, s.auto_verify_enabled, s.auto_verify_rules')
            ->selectSub(self::labSwitch('results.one_step_approval', $companyId), 'one_step')->selectSub(self::labSwitch('results.allow_self_verification', $companyId), 'self_verify')->get()->groupBy('department_id');

        // lab-wide switches beat the department rows: verify + approve as one act, and "whoever typed a result may also verify it" (one-person labs)
        $first = $rows->first()?->first();
        $on = fn (?string $v, string $key) => $v === null ? (bool) ((config('lab.defaults') ?? [])[$key] ?? false) : json_decode($v, true) === true;
        $labWide = ($on($first?->one_step, 'results.one_step_approval') ? ['requires_verification' => false, 'auto_verify_enabled' => false] : [])
            + ($on($first?->self_verify, 'results.allow_self_verification') ? ['allow_self_verification' => true] : []);

        $out = [];
        foreach ($departmentIds as $id) {
            $group = $rows->get($id, collect());
            $imaging = (bool) ($group->first()->is_imaging ?? false);
            $row = $group->filter(fn ($r) => $r->sid !== null)->sortByDesc(fn ($r) => $r->branch_id === null ? 0 : 1)->first();
            $defaults = $imaging ? self::IMAGING + self::DEFAULTS : self::DEFAULTS;
            if ($row === null) {
                $out[$id] = $labWide + $defaults + ['imaging' => $imaging];

                continue;
            }
            // a row that still names the stock results.* permission means "default": imaging departments then use the imaging permissions
            $perm = fn (string $col) => $imaging && $row->{$col} === self::DEFAULTS[$col] ? self::IMAGING[$col] : $row->{$col};
            $out[$id] = $labWide + [
                'enter_permission' => $perm('enter_permission'), 'verify_permission' => $perm('verify_permission'), 'approve_permission' => $perm('approve_permission'),
                'requires_verification' => (bool) $row->requires_verification, 'allow_self_verification' => (bool) $row->allow_self_verification,
                'critical_call_required' => (bool) $row->critical_call_required, 'auto_verify_enabled' => (bool) $row->auto_verify_enabled,
                'auto_verify_rules' => json_decode((string) $row->auto_verify_rules, true) ?: [], 'imaging' => $imaging,
            ];
        }

        return $out;
    }

    private static function labSwitch(string $key, string $companyId): Builder
    {
        return DB::table('settings')->selectRaw('value::text')->where('company_id', $companyId)->where('key', $key)->whereNull('branch_id')->limit(1);
    }

    /** Amending / second-signing a released result: imaging lines need imaging.*, everything else results.*. @return 'imaging'|'results' */
    public static function scopeOfItem(string $orderItemId): string
    {
        $imaging = DB::table('order_items as oi')->forCompany()->join('tests as t', 't.id', '=', 'oi.test_id')->join('departments as d', 'd.id', '=', 't.department_id')
            ->where('oi.id', $orderItemId)->selectRaw(self::IMAGING_SQL.' as imaging')->value('imaging');

        return $imaging ? 'imaging' : 'results';
    }

    public static function allowSelfApproval(): bool
    {
        return (bool) LabSettings::get('results.allow_self_approval', false);
    }
}
