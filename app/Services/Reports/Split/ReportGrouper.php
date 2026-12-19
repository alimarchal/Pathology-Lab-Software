<?php

namespace App\Services\Reports\Split;

use App\Models\Order\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Decides how many printed reports an order produces (addendum 21.2). The invoice is NOT affected: one order = one invoice.
 *
 * Setting (table settings, group `reports`): `reports.split` = combined | by_department | per_test, company-wide with an optional branch row;
 * `reports.split.dept.<department uuid>` = the same values as a per-department override (branch row beats the company row).
 *
 * Built-in default: tests that need their own reader (imaging, histopathology, cytology, ECG/echo) are always printed as their own report
 * per department, unless a department override says otherwise, or the general mode is already finer (per_test).
 *
 * Queries: 2 (order lines + departments + modality in one, settings in one) regardless of the number of tests.
 */
class ReportGrouper
{
    public const MODES = ['combined', 'by_department', 'per_test'];

    public const KEY = 'reports.split';

    /** Effective mode when no setting row exists: one report per ordered test (panels/packages count as one line). */
    public const DEFAULT_MODE = 'per_test';

    /** narrative_templates.modality values printed as their own report by default */
    public const SEPARATE_MODALITIES = ['ultrasound', 'xray', 'ct', 'mri', 'doppler', 'ecg', 'echo', 'histopathology', 'cytology'];

    /** @return list<ReportGroup> ordered like the printed result sheet (department order, then test order) */
    public function groupsFor(Order $order): array
    {
        $cid = (string) $order->company_id;
        $items = DB::select(
            'SELECT oi.id AS item_id, t.id AS test_id, t.code AS test_code, t.name AS test_name, t.kind, d.id AS department_id, d.code AS dept_code, d.name AS dept_name,
                    nt.modality
             FROM order_items oi
             JOIN tests t ON t.company_id = oi.company_id AND t.id = oi.test_id
             JOIN departments d ON d.company_id = t.company_id AND d.id = t.department_id
             LEFT JOIN narrative_templates nt ON nt.company_id = t.company_id AND nt.id = t.narrative_template_id
             WHERE oi.company_id = ? AND oi.order_id = ? AND oi.item_type = \'test\' AND oi.status <> \'cancelled\'
             ORDER BY d.sort_order, d.name, t.sort_order, t.name',
            [$cid, $order->getKey()],
        );

        [$general, $perDept] = $this->settings($cid, $order->branch_id);

        $groups = [];

        foreach ($items as $it) {
            $mode = $perDept[$it->department_id] ?? match (true) {
                $this->needsOwnReport($it) => $general === 'per_test' ? 'per_test' : 'by_department',
                default => $general,
            };

            $g = match ($mode) {
                'per_test' => new ReportGroup('item:'.$it->item_id, 'per_test', $it->test_name, $it->department_id, strtoupper($it->test_code)),
                'by_department' => new ReportGroup('dept:'.$it->department_id, 'by_department', $it->dept_name, $it->department_id, strtoupper($it->dept_code)),
                default => new ReportGroup('all', 'combined', null, null, ''),
            };

            $groups[$g->key] ??= $g;
            $groups[$g->key]->itemIds[] = $it->item_id;
            $groups[$g->key]->departmentIds[$it->department_id] = $it->department_id;
        }

        foreach ($groups as $g) {
            $g->departmentIds = array_values($g->departmentIds);
        }

        return array_values($groups);
    }

    /** @return array{0: string, 1: array<string, string>} [general mode of this branch, department_id => override] */
    public function settings(string $companyId, ?string $branchId): array
    {
        $rows = DB::table('settings')->where('company_id', $companyId)->where('key', 'like', self::KEY.'%')
            ->where(fn ($q) => $q->whereNull('branch_id')->when($branchId, fn ($w) => $w->orWhere('branch_id', $branchId)))
            ->orderByRaw('branch_id IS NULL DESC') // company rows first, branch rows overwrite them below
            ->get(['key', 'branch_id', 'value']);

        $general = self::DEFAULT_MODE;
        $perDept = [];

        foreach ($rows as $r) {
            $v = json_decode((string) $r->value, true);

            if (! is_string($v) || ! in_array($v, self::MODES, true)) {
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

    /** Write the company default / a branch default / a department override ($mode null removes the row). */
    public function put(string $companyId, ?string $branchId, ?string $departmentId, ?string $mode): void
    {
        if ($mode !== null && ! in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('Unknown report split mode.');
        }

        $key = $departmentId === null ? self::KEY : self::KEY.'.dept.'.$departmentId;
        $scope = DB::table('settings')->where('company_id', $companyId)->where('key', $key);
        $branchId === null ? $scope->whereNull('branch_id') : $scope->where('branch_id', $branchId);

        if ($mode === null) {
            $scope->delete();

            return;
        }

        if ($scope->exists()) {
            $scope->update(['value' => json_encode($mode), 'updated_at' => now()]);

            return;
        }

        DB::table('settings')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $companyId, 'branch_id' => $branchId, 'group' => 'reports', 'key' => $key,
            'value' => json_encode($mode), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function needsOwnReport(object $it): bool
    {
        return $it->kind === 'imaging' || in_array($it->modality, self::SEPARATE_MODALITIES, true);
    }
}
