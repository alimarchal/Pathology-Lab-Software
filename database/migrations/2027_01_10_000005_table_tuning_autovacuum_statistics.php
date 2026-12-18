<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Per-table tuning for a 2 vCPU / 2 GB server (docs/database.md has the reasoning and the measurements).
 *
 * 1. Autovacuum. The defaults (vacuum at 20% dead rows, analyze at 10% changed) mean a 4M-row results table waits for 800,000 dead tuples before
 *    it is vacuumed and 400,000 changed rows before its statistics are refreshed, which is where bad plans and bloat come from. Big tables get 2% / 1%
 *    plus autovacuum_vacuum_insert_scale_factor (PG13+) so append-mostly tables are still vacuumed: that is what sets the visibility map bits that
 *    index-only scans (the covering indexes below) depend on. Tiny, very hot tables (number_sequences, queues, sessions) get a fixed small threshold
 *    instead of a percentage.
 * 2. fillfactor 50 on number_sequences: one row per document type is UPDATEd for every order/invoice/receipt; with free space in the page those updates are
 *    HOT (no index maintenance, no table growth). Other tables are not given a low fillfactor because their UPDATEs change columns that are in an index
 *    (status in partial-index predicates), so HOT would not apply and the space would be wasted.
 * 3. Statistics. company_id, branch_id and status are strongly correlated (a branch belongs to exactly one company); PostgreSQL multiplies their
 *    selectivities, so `company_id = ? AND branch_id = ?` is estimated ~2x too low and joins pick the wrong strategy. Extended statistics
 *    (dependencies + MCV lists) fix that; a higher per-column target sharpens the skewed status/flag/test columns.
 *
 * Partitions of audit_logs / stock_movements are append-only: only insert-triggered vacuum and analyze matter. Partitioned parents cannot carry
 * storage parameters, so they are set on each partition (lab_ensure_year_partition does the same for the partitions it creates).
 */
return new class extends Migration
{
    private const BIG = ['orders', 'order_items', 'results', 'samples', 'invoices', 'payments', 'appointments', 'reports', 'report_items', 'accounting_journal_entries', 'accounting_journal_entry_lines', 'stock_batches', 'patients', 'notifications', 'invoice_items'];

    private const HOT_SMALL = ['number_sequences', 'jobs', 'sessions', 'cache', 'cache_locks', 'daily_branch_stats', 'daily_department_stats', 'cashier_shifts'];

    /** [name, table, columns] */
    private const STATS = [
        ['orders_company_branch_status_st', 'orders', 'company_id, branch_id, status'],
        ['order_items_company_status_st', 'order_items', 'company_id, status'],
        ['results_company_status_flag_st', 'results', 'company_id, status, flag'],
        ['samples_company_branch_status_st', 'samples', 'company_id, branch_id, status'],
        ['invoices_company_branch_status_st', 'invoices', 'company_id, branch_id, status'],
        ['payments_company_branch_method_st', 'payments', 'company_id, branch_id, method'],
        ['appointments_company_branch_status_st', 'appointments', 'company_id, branch_id, status'],
        ['patients_company_branch_st', 'patients', 'company_id, registered_branch_id'],
        ['journal_lines_company_branch_account_st', 'accounting_journal_entry_lines', 'company_id, branch_id, account_id'],
        ['audit_logs_company_type_event_st', 'audit_logs', 'company_id, auditable_type, event'],
    ];

    private const TARGETS = [
        'orders' => ['company_id', 'branch_id', 'status', 'patient_id'], 'order_items' => ['status', 'test_id'], 'results' => ['status', 'parameter_id', 'flag'],
        'invoices' => ['status', 'branch_id'], 'payments' => ['method', 'branch_id'], 'patients' => ['company_id'], 'notifications' => ['notifiable_id'],
    ];

    public function up(): void
    {
        // new yearly partitions are created with the append-only storage parameters (replaces the function of migration ...000001)
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION lab_ensure_year_partition(parent regclass, yr int) RETURNS text LANGUAGE plpgsql AS $$
DECLARE
    parent_name text := (SELECT relname FROM pg_class WHERE oid = parent);
    part_name   text := parent_name || '_' || yr;
    dflt_name   text := parent_name || '_default';
    key         text := lab_partition_key(parent);
    lo          timestamptz := make_timestamptz(yr, 1, 1, 0, 0, 0, 'UTC');
    hi          timestamptz := make_timestamptz(yr + 1, 1, 1, 0, 0, 0, 'UTC');
    has_default boolean := to_regclass(quote_ident(dflt_name)) IS NOT NULL;
    stranded    boolean := false;
    moved       bigint := 0;
BEGIN
    IF key IS NULL THEN
        RAISE EXCEPTION '% is not a RANGE-partitioned table', parent;
    END IF;
    IF to_regclass(quote_ident(part_name)) IS NOT NULL THEN
        RETURN 'exists';
    END IF;

    IF has_default THEN
        EXECUTE format('SELECT EXISTS (SELECT 1 FROM %I WHERE %I >= %L AND %I < %L)', dflt_name, key, lo, key, hi) INTO stranded;
    END IF;

    IF NOT stranded THEN
        BEGIN
            EXECUTE format('CREATE TABLE %I PARTITION OF %I FOR VALUES FROM (%L) TO (%L) WITH (autovacuum_vacuum_insert_scale_factor = 0.05, autovacuum_analyze_scale_factor = 0.02)', part_name, parent_name, lo, hi);
        EXCEPTION WHEN invalid_object_definition THEN
            RETURN 'covered by another partition';  -- an operator-named partition already spans this year
        END;
        RETURN 'created';
    END IF;

    -- rows of that year are in the default partition: create the partition detached from them, move, re-attach the default
    EXECUTE format('ALTER TABLE %I DETACH PARTITION %I', parent_name, dflt_name);
    BEGIN
        EXECUTE format('CREATE TABLE %I PARTITION OF %I FOR VALUES FROM (%L) TO (%L) WITH (autovacuum_vacuum_insert_scale_factor = 0.05, autovacuum_analyze_scale_factor = 0.02)', part_name, parent_name, lo, hi);
        EXECUTE format('ALTER TABLE %I DISABLE TRIGGER USER', dflt_name);   -- the append-only guard would reject the DELETE half of the move
        EXECUTE format('WITH m AS (DELETE FROM %I WHERE %I >= %L AND %I < %L RETURNING *) INSERT INTO %I SELECT * FROM m', dflt_name, key, lo, key, hi, parent_name);
        GET DIAGNOSTICS moved = ROW_COUNT;
        EXECUTE format('ALTER TABLE %I ENABLE TRIGGER USER', dflt_name);
    EXCEPTION WHEN OTHERS THEN
        -- never leave the table without its default partition
        EXECUTE format('ALTER TABLE %I ATTACH PARTITION %I DEFAULT', parent_name, dflt_name);
        RAISE;
    END;
    EXECUTE format('ALTER TABLE %I ATTACH PARTITION %I DEFAULT', parent_name, dflt_name);
    RETURN 'created, moved ' || moved || ' rows out of ' || dflt_name;
END
$$;
SQL);

        foreach (self::BIG as $t) {
            DB::unprepared("ALTER TABLE {$t} SET (autovacuum_vacuum_scale_factor = 0.02, autovacuum_analyze_scale_factor = 0.01, autovacuum_vacuum_insert_scale_factor = 0.05)");
        }
        foreach (self::HOT_SMALL as $t) {
            if ($this->exists($t)) {
                DB::unprepared("ALTER TABLE {$t} SET (autovacuum_vacuum_scale_factor = 0, autovacuum_vacuum_threshold = 100, autovacuum_analyze_scale_factor = 0, autovacuum_analyze_threshold = 100)");
            }
        }
        DB::unprepared('ALTER TABLE number_sequences SET (fillfactor = 50)');

        // append-only partitions
        DB::unprepared(<<<'SQL'
DO $$
DECLARE p record;
BEGIN
    FOR p IN SELECT partition_name FROM lab_partitions LOOP
        EXECUTE format('ALTER TABLE %I SET (autovacuum_vacuum_insert_scale_factor = 0.05, autovacuum_analyze_scale_factor = 0.02)', p.partition_name);
    END LOOP;
END $$;
SQL);

        foreach (self::TARGETS as $table => $columns) {
            foreach ($columns as $c) {
                DB::unprepared("ALTER TABLE {$table} ALTER COLUMN {$c} SET STATISTICS 500");
            }
        }
        foreach (self::STATS as [$name, $table, $cols]) {
            DB::unprepared("CREATE STATISTICS IF NOT EXISTS {$name} (dependencies, ndistinct, mcv) ON {$cols} FROM {$table}");
        }
        foreach (array_unique(array_merge(array_keys(self::TARGETS), array_column(self::STATS, 1))) as $t) {
            DB::unprepared("ANALYZE {$t}");
        }
    }

    public function down(): void
    {
        foreach (self::STATS as [$name]) {
            DB::unprepared("DROP STATISTICS IF EXISTS {$name}");
        }
        foreach (self::TARGETS as $table => $columns) {
            foreach ($columns as $c) {
                DB::unprepared("ALTER TABLE {$table} ALTER COLUMN {$c} SET STATISTICS -1");
            }
        }
        DB::unprepared(<<<'SQL'
DO $$
DECLARE p record;
BEGIN
    FOR p IN SELECT partition_name FROM lab_partitions LOOP
        EXECUTE format('ALTER TABLE %I RESET (autovacuum_vacuum_insert_scale_factor, autovacuum_analyze_scale_factor)', p.partition_name);
    END LOOP;
END $$;
SQL);
        DB::unprepared('ALTER TABLE number_sequences RESET (fillfactor)');
        foreach (array_merge(self::BIG, self::HOT_SMALL) as $t) {
            if ($this->exists($t)) {
                DB::unprepared("ALTER TABLE {$t} RESET (autovacuum_vacuum_scale_factor, autovacuum_vacuum_threshold, autovacuum_analyze_scale_factor, autovacuum_analyze_threshold, autovacuum_vacuum_insert_scale_factor)");
            }
        }
    }

    private function exists(string $table): bool
    {
        return DB::selectOne('SELECT to_regclass(?) AS t', [$table])->t !== null;
    }
};
