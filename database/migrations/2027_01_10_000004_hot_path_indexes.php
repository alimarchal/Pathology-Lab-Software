<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Indexes found by EXPLAIN (ANALYZE, BUFFERS) against the load data set (1M orders, 4M order items, 1M invoices, 2M journal lines; php artisan lab:load-seed).
 * Every index below serves one named query; the index catalogue in docs/database.md lists them with the numbers.
 *
 *   patients_mrn_lower_idx          global patient search by MRN runs `lower(mrn) = ?`; the plain (company_id, mrn) unique index cannot serve it (200 ms seq scan of 200k rows).
 *   orders_branch_date_idx          orders list: ORDER BY ordered_at DESC, id DESC under (company, branch). The id tie-break makes keyset pagination exact and the
 *                                   sort free; the old index had no id and forced a sort of the whole branch for deep pages.
 *   orders_company_date_idx         the same for owners/managers who see every branch (no branch predicate), and the dashboard refresher's company-wide date scans.
 *   orders_open_date_idx            "open orders" screen: partial, so it stays small however large the history grows.
 *   order_items_worklist_idx        gains INCLUDE (order_id) so the dashboard's "to verify / to approve" counts and the worklist can join orders without a heap visit.
 *   order_items_order_cover_idx     (company_id, order_id) INCLUDE (net_price, status): order revenue joins (top referrers on the dashboard, report data, invoicing
 *                                   totals) become index-only; 640 ms -> 160 ms for 30 days at 1M orders. Replaces order_items_order_idx (same leading columns,
 *                                   still backs the order_items -> orders foreign key).
 *   invoices_branch_created_idx     invoice list ORDER BY created_at DESC under (company, branch): was a parallel seq scan + 30 MB external sort per page.
 *   invoices_outstanding_branch_idx dashboard dues total / overdue count (index-only, partial on the two open statuses).
 *   reports_generated_idx           reports list ORDER BY generated_at DESC (company-wide); was a seq scan of all reports.
 *   stock_movements_company_moved_idx   movement ledger ORDER BY moved_at DESC; one index per partition, merged by the planner (MergeAppend), LIMIT stops early.
 *   accounting_jel_account_branch_idx   trial balance and account statement: rows arrive ordered by account (no sort / no spill) and the branch filter is part of
 *                                       the index condition instead of a post-filter that threw away 226k rows.
 *
 * All statements are idempotent (IF NOT EXISTS / IF EXISTS). CREATE INDEX on a partitioned parent cascades to every partition, including future ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE INDEX IF NOT EXISTS patients_mrn_lower_idx ON patients (company_id, lower(mrn)) WHERE deleted_at IS NULL;

DROP INDEX IF EXISTS orders_branch_date_idx;
CREATE INDEX orders_branch_date_idx ON orders (company_id, branch_id, ordered_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS orders_company_date_idx ON orders (company_id, ordered_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS orders_open_date_idx ON orders (company_id, branch_id, ordered_at DESC, id DESC) WHERE status IN ('registered', 'sample_collected', 'in_progress');

DROP INDEX IF EXISTS order_items_worklist_idx;
CREATE INDEX order_items_worklist_idx ON order_items (company_id, status, tat_due_at) INCLUDE (order_id)
    WHERE status IN ('pending', 'sample_collected', 'in_progress', 'resulted', 'verified');

CREATE INDEX IF NOT EXISTS order_items_order_cover_idx ON order_items (company_id, order_id) INCLUDE (net_price, status);
DROP INDEX IF EXISTS order_items_order_idx;

CREATE INDEX IF NOT EXISTS invoices_branch_created_idx ON invoices (company_id, branch_id, created_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS invoices_outstanding_branch_idx ON invoices (company_id, branch_id, due_date) INCLUDE (balance) WHERE status IN ('issued', 'partially_paid');

CREATE INDEX IF NOT EXISTS reports_generated_idx ON reports (company_id, generated_at DESC, id DESC);

CREATE INDEX IF NOT EXISTS stock_movements_company_moved_idx ON stock_movements (company_id, moved_at DESC, id DESC);

CREATE INDEX IF NOT EXISTS accounting_jel_account_branch_idx ON accounting_journal_entry_lines (company_id, account_id, branch_id, entry_date) INCLUDE (debit, credit) WHERE is_posted;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP INDEX IF EXISTS accounting_jel_account_branch_idx;
DROP INDEX IF EXISTS stock_movements_company_moved_idx;
DROP INDEX IF EXISTS reports_generated_idx;
DROP INDEX IF EXISTS invoices_outstanding_branch_idx;
DROP INDEX IF EXISTS invoices_branch_created_idx;

CREATE INDEX IF NOT EXISTS order_items_order_idx ON order_items (company_id, order_id);
DROP INDEX IF EXISTS order_items_order_cover_idx;

DROP INDEX IF EXISTS order_items_worklist_idx;
CREATE INDEX order_items_worklist_idx ON order_items (company_id, status, tat_due_at)
    WHERE status IN ('sample_collected', 'in_progress', 'resulted', 'verified');

DROP INDEX IF EXISTS orders_open_date_idx;
DROP INDEX IF EXISTS orders_company_date_idx;
DROP INDEX IF EXISTS orders_branch_date_idx;
CREATE INDEX orders_branch_date_idx ON orders (company_id, branch_id, ordered_at DESC);

DROP INDEX IF EXISTS patients_mrn_lower_idx;
SQL);
    }
};
