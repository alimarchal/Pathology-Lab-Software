<?php

namespace App\Services\Reports;

use App\Exceptions\LabRuleViolation;
use App\Jobs\AutoFinalizeReports;
use App\Models\Order\Order;
use App\Models\Result\Report;
use App\Models\User;
use App\Services\Reports\Split\ReportGrouper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Issue each report of a visit by itself as soon as ITS lines are all approved (addendum 21.2: radiology / histopathology reports have their own
 * signer and release time; a combined report waits for the whole visit).
 *
 * Switch (off by default): setting `reports.auto_finalize` (company default, per-branch override) and `reports.auto_finalize.dept.{department_id}`
 * (per-department override). A report group is automatic only when EVERY department in it is on, so one "off" department keeps its group manual.
 *
 * Auto-issue never decides money or amendments: the payment hold (ReleaseGate) applies exactly as for a manual issue (the PDF exists, the release
 * waits for payment, ReportLifecycleService::releaseIfPaid lets it out when the invoice is paid; only a person holding reports.release_unpaid can
 * override, with a reason), and a group that already has a final report is never re-issued here (that is an amendment).
 * The approver signs, so the approver must hold reports.sign; otherwise the group is left for the counter and an audit row says why.
 */
class AutoFinalizeService
{
    public const KEY = 'reports.auto_finalize';

    public function __construct(private readonly ReportGrouper $grouper, private readonly ReportLifecycleService $lifecycle, private readonly ReportAudit $audit) {}

    /** @return array{0: bool, 1: array<string, bool>} [company/branch default, department_id => override] */
    public function settings(string $companyId, ?string $branchId): array
    {
        $rows = DB::table('settings')->where('company_id', $companyId)->where('key', 'like', self::KEY.'%')
            ->where(fn ($q) => $q->whereNull('branch_id')->when($branchId, fn ($w) => $w->orWhere('branch_id', $branchId)))
            ->orderByRaw('branch_id IS NULL DESC') // company rows first, branch rows overwrite them
            ->get(['key', 'value']);

        $general = false;
        $perDept = [];
        foreach ($rows as $r) {
            $v = json_decode((string) $r->value, true);
            if (! is_bool($v)) {
                continue;
            }
            if ($r->key === self::KEY) {
                $general = $v;
            } elseif (preg_match('/^'.preg_quote(self::KEY.'.dept.', '/').'([0-9a-f-]{36})$/', $r->key, $m)) {
                $perDept[$m[1]] = $v;
            }
        }

        return [$general, $perDept];
    }

    /** Cheap gate for the approval path: any switch row at all for this company (so a lab that never uses it pays one indexed query). */
    public function configured(string $companyId): bool
    {
        return DB::table('settings')->where('company_id', $companyId)->where('key', 'like', self::KEY.'%')->exists();
    }

    /** Called by the approval services; queues the issue so approving stays fast. */
    public function afterApproval(Order $order, User $approver): void
    {
        if ($this->configured((string) $order->company_id)) {
            AutoFinalizeReports::dispatch((string) $order->company_id, $order->branch_id, (string) $order->getKey(), (string) $approver->getKey());
        }
    }

    /** Write the default / a branch default / a department override ($on null removes the row). */
    public function put(string $companyId, ?string $branchId, ?string $departmentId, ?bool $on): void
    {
        $key = $departmentId === null ? self::KEY : self::KEY.'.dept.'.$departmentId;
        $scope = DB::table('settings')->where('company_id', $companyId)->where('key', $key);
        $branchId === null ? $scope->whereNull('branch_id') : $scope->where('branch_id', $branchId);

        if ($on === null) {
            $scope->delete();

            return;
        }
        if ($scope->exists()) {
            $scope->update(['value' => json_encode($on), 'updated_at' => now()]);

            return;
        }
        DB::table('settings')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $companyId, 'branch_id' => $branchId, 'group' => 'reports', 'key' => $key,
            'value' => json_encode($on), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Issue every report group of the order that is complete, switched on and not issued yet.
     *
     * @return list<Report>
     */
    public function run(Order $order, User $approver): array
    {
        [$general, $perDept] = $this->settings((string) $order->company_id, $order->branch_id);
        $made = [];

        foreach ($this->grouper->groupsFor($order) as $group) {
            $on = $group->departmentIds !== [] && collect($group->departmentIds)->every(fn ($d) => $perDept[$d] ?? $general);
            if (! $on || ! $this->lifecycle->readyForFirstIssue($order, $group)) {
                continue;
            }
            if (! $this->mayAutoSign($approver, (string) $order->company_id)) {
                $this->audit->custom((string) $order->company_id, (string) $order->branch_id, 'report_auto_finalize_skipped', 'order', (string) $order->getKey(), null, ['group' => $group->key, 'reason' => 'approver_cannot_sign']);

                continue;
            }

            try {
                $reports = $this->lifecycle->finalizeAll($order, $approver, ['groups' => [$group->key]]);
            } catch (LabRuleViolation $e) {
                // a range turned unreviewed since approval and the lab blocks that: leave the report for a person (the reason is audited)
                $this->audit->custom((string) $order->company_id, (string) $order->branch_id, 'report_auto_finalize_skipped', 'order', (string) $order->getKey(), null, ['group' => $group->key, 'reason' => $e->reason]);

                continue;
            }

            foreach ($reports as $report) {
                $held = $report->released_at === null;
                $this->audit->custom((string) $order->company_id, (string) $order->branch_id, 'report_auto_finalized', $report->getMorphClass(), (string) $report->getKey(), null, ['group' => $group->key, 'held_unpaid' => $held]);
                $made[] = $report;
            }
        }

        return $made;
    }

    private function mayAutoSign(User $by, string $companyId): bool
    {
        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($companyId);

        try {
            return $by->unsetRelation('roles')->unsetRelation('permissions')->can('reports.sign');
        } finally {
            $registrar->setPermissionsTeamId($previous);
        }
    }
}
