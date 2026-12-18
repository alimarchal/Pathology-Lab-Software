<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Partition maintenance for the append-only tables (audit_logs, stock_movements): yearly RANGE partitions on a timestamptz column.
 * The first migrations created 2026..2029 plus a DEFAULT partition; nothing created the next ones. These functions (called by the monthly
 * `lab:partitions:maintain` schedule and by the load seeder) are idempotent:
 *
 *   lab_ensure_year_partition(parent, year)  creates <parent>_<year> FOR VALUES FROM (year-01-01 UTC) TO (year+1-01-01 UTC). If rows for that year
 *                                            already sit in the DEFAULT partition (somebody forgot to run maintenance) they are MOVED into the new
 *                                            partition (default detached, rows moved, default re-attached) because PostgreSQL refuses to create a
 *                                            partition whose range overlaps rows in the default one.
 *   lab_maintain_partitions(years_ahead)     ensures current year .. current+years_ahead for every registered table, plus every past year that
 *                                            has rows stranded in a default partition. Returns one row per action.
 *   lab_partitions                           view: one row per partition with bounds, estimated rows and size (monitoring / retention).
 *
 * Plain PL/pgSQL, PostgreSQL 13+ (no 17/18 features). DETACH PARTITION (not CONCURRENTLY: that cannot run inside a function) takes a short
 * ACCESS EXCLUSIVE lock on the parent, which is why the schedule runs at 01:15 and normally finds nothing to move.
 * Row triggers (the append-only guards) are bypassed ONLY for the default partition's own rows during the move, never for live data.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION lab_partition_key(parent regclass) RETURNS text LANGUAGE sql STABLE AS $$
    SELECT (regexp_match(pg_get_partkeydef(parent), '\(([a-z_]+)\)'))[1]
$$;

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
            EXECUTE format('CREATE TABLE %I PARTITION OF %I FOR VALUES FROM (%L) TO (%L)', part_name, parent_name, lo, hi);
        EXCEPTION WHEN invalid_object_definition THEN
            RETURN 'covered by another partition';  -- an operator-named partition already spans this year
        END;
        RETURN 'created';
    END IF;

    -- rows of that year are in the default partition: create the partition detached from them, move, re-attach the default
    EXECUTE format('ALTER TABLE %I DETACH PARTITION %I', parent_name, dflt_name);
    BEGIN
        EXECUTE format('CREATE TABLE %I PARTITION OF %I FOR VALUES FROM (%L) TO (%L)', part_name, parent_name, lo, hi);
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

CREATE OR REPLACE FUNCTION lab_maintain_partitions(years_ahead int DEFAULT 2)
RETURNS TABLE (parent_table text, partition_year int, action text) LANGUAGE plpgsql AS $$
DECLARE
    t   text;
    y   int;
    key text;
    this_year int := extract(year FROM now() AT TIME ZONE 'UTC')::int;
BEGIN
    FOREACH t IN ARRAY ARRAY['audit_logs', 'stock_movements'] LOOP
        IF to_regclass(t) IS NULL THEN CONTINUE; END IF;
        key := lab_partition_key(t::regclass);
        -- past years that have rows stranded in the default partition, then current .. current+N
        FOR y IN SELECT generate_series(this_year, this_year + years_ahead)
        LOOP
            parent_table := t; partition_year := y; action := lab_ensure_year_partition(t::regclass, y);
            RETURN NEXT;
        END LOOP;
        IF to_regclass(t || '_default') IS NOT NULL THEN
            FOR y IN EXECUTE format('SELECT DISTINCT extract(year FROM %I AT TIME ZONE ''UTC'')::int FROM %I ORDER BY 1', key, t || '_default') LOOP
                parent_table := t; partition_year := y; action := lab_ensure_year_partition(t::regclass, y);
                RETURN NEXT;
            END LOOP;
        END IF;
    END LOOP;
END
$$;

CREATE OR REPLACE VIEW lab_partitions AS
SELECT p.relname::text AS parent_table, c.relname::text AS partition_name,
       pg_get_expr(c.relpartbound, c.oid) AS bounds,
       (regexp_match(pg_get_expr(c.relpartbound, c.oid), 'FROM \(''([^'']+)''\)'))[1]::timestamptz AS range_from,
       (regexp_match(pg_get_expr(c.relpartbound, c.oid), 'TO \(''([^'']+)''\)'))[1]::timestamptz AS range_to,
       c.relname LIKE '%\_default' AS is_default,
       c.reltuples::bigint AS estimated_rows,
       pg_total_relation_size(c.oid) AS total_bytes
FROM pg_inherits i
JOIN pg_class p ON p.oid = i.inhparent
JOIN pg_class c ON c.oid = i.inhrelid
WHERE p.relkind = 'p' AND p.relname IN ('audit_logs', 'stock_movements');
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP VIEW IF EXISTS lab_partitions;
DROP FUNCTION IF EXISTS lab_maintain_partitions(int);
DROP FUNCTION IF EXISTS lab_ensure_year_partition(regclass, int);
DROP FUNCTION IF EXISTS lab_partition_key(regclass);
SQL);
    }
};
