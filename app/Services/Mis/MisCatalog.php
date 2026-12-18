<?php

namespace App\Services\Mis;

/**
 * The MIS report library: what exists, who may open it, what columns it has. One place, so the hub, the screen, the CSV and the tests agree.
 * Column types: text, int, money (2 decimals, strings), pct, date, datetime, minutes, status. `sum` = the totals row adds that column up.
 */
final class MisCatalog
{
    /** @var list<string> */
    public const GROUPS = ['money', 'sales', 'lab', 'quality', 'store'];

    /**
     * perm: 'ops' = reports.view or analytics.view, 'money' = ops AND analytics.financial; extra = one more permission required (e.g. stock.view).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        $c = fn (string $key, string $label, string $type = 'text', bool $sum = false) => ['key' => $key, 'label' => $label, 'type' => $type, 'sum' => $sum];
        $m = fn (string $key, string $label) => $c($key, $label, 'money', true);
        $i = fn (string $key, string $label) => $c($key, $label, 'int', true);

        return [
            'daily-collection' => ['group' => 'money', 'title' => 'Daily collection', 'perm' => 'money', 'filters' => ['branch'], 'summary' => false, 'columns' => [
                $c('day', 'Day', 'date'), $c('cashier', 'Cashier'), $m('cash', 'Cash'), $m('card', 'Card'), $m('bank_transfer', 'Bank transfer'), $m('cheque', 'Cheque'), $m('wallet', 'Wallet'), $m('online', 'Online'),
                $m('collected', 'Collected'), $m('refunded', 'Refunded'), $m('net', 'Net'),
            ]],
            'shift-reconciliation' => ['group' => 'money', 'title' => 'Cashier shift reconciliation', 'perm' => 'money', 'filters' => ['branch'], 'summary' => false, 'columns' => [
                $c('cashier', 'Cashier'), $c('branch', 'Branch'), $c('opened_at', 'Opened', 'datetime'), $c('closed_at', 'Closed', 'datetime'), $m('opening_cash', 'Opening cash'), $m('cash_in', 'Cash received'), $m('cash_out', 'Cash refunded'),
                $m('other_in', 'Card / other received'), $m('expected', 'Expected cash'), $m('counted', 'Counted cash'), $m('variance', 'Variance'), $c('status', 'Status', 'status'),
            ]],
            'refunds' => ['group' => 'money', 'title' => 'Refunds', 'perm' => 'money', 'filters' => ['branch'], 'summary' => false, 'columns' => [
                $c('day', 'Day', 'date'), $c('refund_no', 'Refund no'), $c('branch', 'Branch'), $c('method', 'Method', 'status'), $m('amount', 'Amount'), $c('reason', 'Reason'), $c('cashier', 'Refunded by'), $c('approved_by', 'Approved by'),
            ]],
            'discounts' => ['group' => 'money', 'title' => 'Discounts and waivers', 'perm' => 'money', 'filters' => ['branch'], 'summary' => false, 'columns' => [
                $c('day', 'Day', 'date'), $c('entry', 'Type', 'status'), $c('invoice_no', 'Invoice'), $c('branch', 'Branch'), $c('reason', 'Reason'), $m('amount', 'Amount'), $c('approved_by', 'Approved by'),
            ]],
            'outstanding-dues' => ['group' => 'money', 'title' => 'Outstanding dues', 'perm' => 'money', 'filters' => ['branch', 'party'], 'summary' => false, 'columns' => [
                $c('party_type', 'Type', 'status'), $c('party', 'Patient / client'), $c('code', 'MRN / code'), $i('invoices', 'Invoices'), $m('b_current', 'Not yet due'), $m('b_1_30', '1-30 days'), $m('b_31_60', '31-60 days'),
                $m('b_61_90', '61-90 days'), $m('b_90', 'Over 90 days'), $m('balance', 'Total due'),
            ]],
            'revenue-branch' => ['group' => 'sales', 'title' => 'Revenue by branch', 'perm' => 'money', 'filters' => ['branch', 'live'], 'summary' => true, 'columns' => [
                $c('branch', 'Branch'), $i('orders', 'Orders'), $i('tests', 'Tests'), $m('gross', 'Gross'), $m('discount', 'Discount'), $m('net', 'Net'), $m('collected', 'Collected'), $m('refunded', 'Refunded'),
            ]],
            'revenue-department' => ['group' => 'sales', 'title' => 'Revenue by department', 'perm' => 'money', 'filters' => ['branch', 'live'], 'summary' => true, 'columns' => [
                $c('department', 'Department'), $i('items', 'Tests'), $m('revenue', 'Revenue'), $c('share', 'Share', 'pct'),
            ]],
            'revenue-test' => ['group' => 'sales', 'title' => 'Revenue by test', 'perm' => 'money', 'filters' => ['branch', 'department'], 'summary' => false, 'columns' => [
                $c('code', 'Code'), $c('test', 'Test'), $c('department', 'Department'), $i('items', 'Count'), $m('revenue', 'Revenue'), $m('avg_price', 'Average price'),
            ]],
            'revenue-doctor' => ['group' => 'sales', 'title' => 'Revenue by referring doctor', 'perm' => 'money', 'filters' => ['branch'], 'summary' => false, 'columns' => [
                $c('referrer', 'Referrer'), $c('kind', 'Kind', 'status'), $i('orders', 'Orders'), $i('items', 'Tests'), $m('revenue', 'Revenue'),
            ]],
            'revenue-centre' => ['group' => 'sales', 'title' => 'Revenue by collection centre', 'perm' => 'money', 'filters' => ['branch'], 'summary' => false, 'columns' => [
                $c('centre', 'Collection centre'), $i('orders', 'Orders'), $i('items', 'Tests'), $m('revenue', 'Revenue'),
            ]],
            'referral-commission' => ['group' => 'sales', 'title' => 'Referral and commission', 'perm' => 'money', 'filters' => ['branch'], 'summary' => false, 'columns' => [
                $c('referrer', 'Referrer'), $c('kind', 'Kind', 'status'), $i('lines', 'Billed lines'), $m('basis', 'Billed amount'), $m('comm_pending', 'Commission unpaid'), $m('comm_paid', 'Commission paid'), $m('comm_total', 'Commission total'), $m('comm_cancelled', 'Cancelled'),
            ]],
            'volume-trend' => ['group' => 'lab', 'title' => 'Test volume trend', 'perm' => 'ops', 'filters' => ['branch', 'live'], 'summary' => true, 'columns' => [
                $c('day', 'Day', 'date'), $i('orders', 'Orders'), $i('cancelled', 'Cancelled'), $i('tests', 'Tests'), $i('patients', 'New patients'), $i('reports', 'Reports'), $i('critical', 'Critical results'),
            ]],
            'tat-department' => ['group' => 'lab', 'title' => 'Turnaround time by department', 'perm' => 'ops', 'filters' => ['branch', 'live'], 'summary' => true, 'columns' => [
                $c('department', 'Department'), $i('items', 'Tests'), $c('avg_tat', 'Average TAT', 'minutes'), $i('breaches', 'Late'), $c('breach_pct', 'Late %', 'pct'),
            ]],
            'tat-breaches' => ['group' => 'lab', 'title' => 'TAT breach list', 'perm' => 'ops', 'filters' => ['branch', 'department'], 'summary' => false, 'columns' => [
                $c('order_no', 'Order'), $c('test', 'Test'), $c('department', 'Department'), $c('branch', 'Branch'), $c('ordered_at', 'Ordered', 'datetime'), $c('due_at', 'Due', 'datetime'), $c('released_at', 'Released', 'datetime'), $c('late_min', 'Late by', 'minutes'),
            ]],
            'pending-work' => ['group' => 'lab', 'title' => 'Pending and overdue tests', 'perm' => 'ops', 'filters' => ['branch', 'department', 'overdue'], 'summary' => false, 'columns' => [
                $c('order_no', 'Order'), $c('test', 'Test'), $c('department', 'Department'), $c('branch', 'Branch'), $c('status', 'Status', 'status'), $c('ordered_at', 'Ordered', 'datetime'), $c('due_at', 'Due', 'datetime'), $c('late_min', 'Overdue by', 'minutes'),
            ]],
            'pending-samples' => ['group' => 'lab', 'title' => 'Samples not yet received', 'perm' => 'ops', 'filters' => ['branch'], 'summary' => false, 'columns' => [
                $c('barcode', 'Barcode'), $c('order_no', 'Order'), $c('branch', 'Branch'), $c('status', 'Status', 'status'), $c('ordered_at', 'Ordered', 'datetime'), $c('collected_at', 'Collected', 'datetime'), $c('age_h', 'Waiting (hours)', 'int'),
            ]],
            'rejected-samples' => ['group' => 'quality', 'title' => 'Rejected samples', 'perm' => 'ops', 'filters' => ['branch'], 'summary' => false, 'columns' => [
                $c('day', 'Day', 'date'), $c('barcode', 'Barcode'), $c('order_no', 'Order'), $c('branch', 'Branch'), $c('reason', 'Reason'), $c('recollect', 'Recollect', 'status'), $c('note', 'Note'),
            ]],
            'repeat-tests' => ['group' => 'quality', 'title' => 'Repeat tests', 'perm' => 'ops', 'filters' => ['branch'], 'summary' => false, 'columns' => [
                $c('mrn', 'MRN'), $c('test', 'Test'), $c('branch', 'Branch'), $c('first_at', 'First ordered', 'datetime'), $c('repeat_at', 'Repeated', 'datetime'), $c('gap_days', 'Days apart', 'int'),
            ]],
            'abnormal-critical' => ['group' => 'quality', 'title' => 'Abnormal and critical results', 'perm' => 'ops', 'filters' => ['branch'], 'summary' => false, 'columns' => [
                $c('department', 'Department'), $i('results', 'Results'), $i('abnormal', 'Abnormal'), $c('abnormal_pct', 'Abnormal %', 'pct'), $i('critical', 'Critical'), $i('notified', 'Critical called'), $i('amended', 'Amended'),
            ]],
            'stock' => ['group' => 'store', 'title' => 'Stock low and expiry', 'perm' => 'ops', 'extra' => 'stock.view', 'filters' => ['branch', 'days'], 'summary' => false, 'columns' => [
                $c('sku', 'SKU'), $c('item', 'Item'), $c('category', 'Category'), $c('on_hand', 'Usable stock', 'int'), $c('reorder_level', 'Reorder level', 'int'), $c('expired_qty', 'Expired', 'int'), $c('expiring_qty', 'Expiring soon', 'int'), $c('next_expiry', 'Next expiry', 'date'), $c('stock_status', 'Status', 'status'),
            ]],
        ];
    }
}
