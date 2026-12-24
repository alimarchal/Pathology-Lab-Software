<?php

namespace App\Services\Results;

use App\Models\Order\Order;
use App\Services\PreviousResultLookup;
use App\Support\Lab\ReferenceRangeSelector;
use App\Support\Lab\UnitConverter;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;

/**
 * Loads a result sheet in a fixed number of queries (1 order+patient, 2 lines+tests+departments, 3 parameters+units, 4 reference ranges,
 * 5 option lists, 6 existing results, 7 previous released values, 8 workflow settings, 9 not-performed switches) no matter how many tests the order has.
 */
class SheetLoader
{
    public function __construct(private CurrentTenant $tenant, private PreviousResultLookup $previous, private WorkflowResolver $workflow, private UnitConverter $units) {}

    public function load(string $orderId): ?SheetContext
    {
        $company = (string) $this->tenant->companyId();

        $order = Order::query()->join('patients as p', 'p.id', '=', 'orders.patient_id')->join('companies as co', 'co.id', '=', 'orders.company_id')->where('orders.id', $orderId)
            ->select('orders.id', 'orders.company_id', 'orders.order_no', 'orders.status', 'orders.priority', 'orders.ordered_at', 'orders.branch_id', 'orders.patient_id',
                'p.name as patient_name', 'p.mrn', 'p.sex', 'p.dob', 'p.is_pregnant', 'co.unit_system')->first();
        if ($order === null) {
            return null;
        }

        $ageDays = ReferenceRangeSelector::ageDays($order->dob, $order->ordered_at);

        $items = DB::table('order_items as oi')->join('tests as t', 't.id', '=', 'oi.test_id')->join('departments as d', 'd.id', '=', 't.department_id')->leftJoin('methods as m', 'm.id', '=', 't.method_id')
            ->where('oi.company_id', $company)->where('oi.order_id', $orderId)->where('oi.item_type', 'test')->where('oi.status', '<>', 'cancelled')
            ->orderBy('d.sort_order')->orderBy('d.name')->orderBy('t.sort_order')->orderBy('t.name')
            ->get(['oi.id', 'oi.test_id', 'oi.status', 'oi.tat_due_at', 'oi.parent_item_id', 't.code', 't.name', 't.kind', 't.department_id', 't.narrative_template_id', 'd.name as department', 'm.name as method'])
            ->keyBy('id');

        if ($items->isEmpty()) {
            return new SheetContext($order, $ageDays, $items, collect(), [], collect(), collect(), collect(), []);
        }

        $params = DB::table('test_parameters as tp')->leftJoin('units as u', 'u.id', '=', 'tp.unit_id')
            ->where('tp.company_id', $company)->whereIn('tp.test_id', $items->pluck('test_id')->unique()->values())->whereNull('tp.deleted_at')->where('tp.is_active', true)
            ->orderBy('tp.test_id')->orderBy('tp.sort_order')
            ->get(['tp.id', 'tp.test_id', 'tp.parent_id', 'tp.kind', 'tp.code', 'tp.name', 'tp.result_type', 'tp.decimals', 'tp.formula', 'tp.allow_default', 'tp.default_value', 'tp.is_reportable', 'u.code as unit']);
        $paramsByTest = $params->groupBy('test_id');
        $leafIds = $params->where('kind', 'parameter')->pluck('id')->values();

        $rangesByParam = $leafIds->isEmpty() ? collect() : DB::table('reference_ranges')->where('company_id', $company)->whereIn('parameter_id', $leafIds)->whereNull('deleted_at')
            ->get(['id', 'parameter_id', 'sex', 'age_min_days', 'age_max_days', 'low', 'high', 'critical_low', 'critical_high', 'text_range', 'effective_from', 'effective_to', 'deleted_at', 'context', 'condition'])->groupBy('parameter_id');
        $ranges = [];
        $numeric = $params->where('result_type', 'numeric')->pluck('id')->flip();
        foreach ($leafIds as $pid) {
            $ranges[$pid] = ReferenceRangeSelector::select($rangesByParam[$pid] ?? [], $order->sex, $ageDays, $order->ordered_at, (bool) $order->is_pregnant)
                // a child outside every stored band gets an explicit "no paediatric range" text, never the adult range and never a silent blank
                ?? (isset($numeric[$pid]) ? ReferenceRangeSelector::paediatricGap($rangesByParam[$pid] ?? [], $ageDays) : null);
        }

        // ranges a clinician has not signed off yet (Settings > Clinical sign-off): the sheet marks every row that uses one
        $unreviewed = $rangesByParam->flatten(1)->filter(fn ($r) => $r->condition === 'needs_review')->pluck('id')->flip()->all();

        $optionIds = $params->where('result_type', 'option')->pluck('id')->values();
        $options = $optionIds->isEmpty() ? collect() : DB::table('parameter_options')->where('company_id', $company)->whereIn('parameter_id', $optionIds)->orderBy('sort_order')
            ->get(['parameter_id', 'label', 'is_abnormal'])->groupBy('parameter_id');

        $results = DB::table('results')->where('company_id', $company)->whereIn('order_item_id', $items->keys())->get()->keyBy(fn ($r) => $r->order_item_id.'|'.$r->parameter_id);

        // one query returns the last 5 approved values per parameter (any branch of this company); the newest is the delta-check "previous"
        $history = $this->previous->historyForPatient($order->patient_id, $leafIds->all(), $orderId)->all();
        foreach ($paramsByTest as $params) {
            foreach ($params as $p) {
                if (isset($history[$p->id])) {   // compared (delta check) and drawn in the unit this parameter is entered in now
                    $history[$p->id] = array_map(fn ($h) => $this->units->alongside($company, $p->code, $h, $p->unit, $p->decimals), $history[$p->id]);
                }
            }
        }
        $previous = collect($history)->map(fn ($rows) => $rows[0])->all();

        $workflow = $this->workflow->forDepartments($company, $order->branch_id, $items->pluck('department_id')->unique()->values()->all());

        $skips = DB::table('result_skips')->where('company_id', $company)->whereIn('order_item_id', $items->keys())->get(['order_item_id', 'parameter_id', 'reason', 'skipped_at'])
            ->keyBy(fn ($r) => $r->order_item_id.'|'.$r->parameter_id)->all();

        return new SheetContext($order, $ageDays, $items, $paramsByTest, $ranges, $options, $results, collect($previous), $workflow, $history, $skips, $unreviewed);
    }
}
