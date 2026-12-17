<?php

namespace App\Services\Reports;

use App\Models\Order\Order;
use Illuminate\Support\Facades\DB;

/**
 * "Reports cannot be released while unpaid" (spec section 5). A report is held when an issued / partially paid invoice of the order still has a
 * balance AND at least one department of the order requires payment before release (department_workflow_settings.release_requires_payment,
 * branch row overriding the company row; default true). Orders without an invoice owe nothing, so they are never held.
 */
class ReleaseGate
{
    /**
     * $itemIds narrows the check to the order lines of ONE report (split reports have their own gate: a report whose departments do not
     * require payment goes out even while another department's report of the same visit is still held). The invoice stays one per order.
     *
     * @param  list<string>|null  $itemIds
     * @return array{required: bool, balance: string, held: bool}
     */
    public function status(Order $order, ?array $itemIds = null): array
    {
        $balance = (string) DB::table('invoices')
            ->where('company_id', $order->company_id)->where('order_id', $order->getKey())->whereIn('status', ['issued', 'partially_paid'])
            ->sum('balance');

        if ((float) $balance <= 0) {
            return ['required' => false, 'balance' => number_format(0, 2, '.', ''), 'held' => false];
        }

        $required = DB::selectOne(
            'SELECT count(*) AS n FROM order_items oi
             JOIN tests t ON t.company_id = oi.company_id AND t.id = oi.test_id
             LEFT JOIN LATERAL (
                 SELECT w.release_requires_payment FROM department_workflow_settings w
                 WHERE w.company_id = t.company_id AND w.department_id = t.department_id AND (w.branch_id = ? OR w.branch_id IS NULL)
                 ORDER BY (w.branch_id IS NULL) LIMIT 1
             ) s ON true
             WHERE oi.company_id = ? AND oi.order_id = ? AND oi.item_type = \'test\' AND oi.status <> \'cancelled\' AND COALESCE(s.release_requires_payment, true)'
            .($itemIds === null ? '' : ' AND oi.id IN ('.implode(',', array_fill(0, max(1, count($itemIds)), '?')).')'),
            [$order->branch_id, $order->company_id, $order->getKey(), ...($itemIds ?? [])],
        )->n > 0;

        return ['required' => $required, 'balance' => number_format((float) $balance, 2, '.', ''), 'held' => $required];
    }
}
