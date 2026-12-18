<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * "Index every FK". PostgreSQL does not index the referencing side of a foreign key; without an index every DELETE/UPDATE of a parent row
 * (and every cascade) scans the child table, and holds its row locks while doing it.
 *
 * lab_fk_gaps() reports foreign keys no index can serve. A key is served when a valid, non-expression btree index
 *   - has the discriminating FK column first (for composite (company_id, x) keys that is x; company_id alone does not discriminate), or
 *   - starts with company_id followed by that column, and
 *   - is not partial, or its predicate is only `col IS NOT NULL` (a predicate like `deleted_at IS NULL` cannot serve the FK check).
 * The Schema test (ForeignKeyIndexTest) and `lab:db:health` call the same function, so a new migration that adds an unindexed FK fails CI.
 *
 * This migration creates what is missing today. Nullable FK columns get a PARTIAL index (WHERE col IS NOT NULL): sparse columns such as
 * cancelled_by / voided_by cost nothing on insert because NULL rows are not stored. Always-populated columns get a full (company_id, col) index.
 * It is idempotent (IF NOT EXISTS) and the index names end in _fk_idx so down() can remove exactly what it added.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION lab_fk_gaps()
RETURNS TABLE (table_name text, constraint_name text, columns text[], nullable boolean) LANGUAGE sql STABLE AS $$
SELECT f.conrelid::regclass::text, f.conname::text,
       (SELECT array_agg(a.attname::text ORDER BY k.ord) FROM unnest(f.conkey) WITH ORDINALITY k(attnum, ord) JOIN pg_attribute a ON a.attrelid = f.conrelid AND a.attnum = k.attnum),
       -- the discriminating (non company_id) columns are all nullable -> a partial index is enough and cheaper
       (SELECT bool_and(NOT a.attnotnull) FROM unnest(f.conkey) k(attnum) JOIN pg_attribute a ON a.attrelid = f.conrelid AND a.attnum = k.attnum WHERE a.attname <> 'company_id')
FROM pg_constraint f
JOIN pg_class t ON t.oid = f.conrelid
JOIN pg_namespace n ON n.oid = t.relnamespace AND n.nspname = current_schema()
WHERE f.contype = 'f' AND f.conparentid = 0
AND NOT EXISTS (
  SELECT 1 FROM pg_index i
  WHERE i.indrelid = f.conrelid AND i.indisvalid AND i.indexprs IS NULL
    AND (i.indpred IS NULL OR pg_get_expr(i.indpred, i.indrelid) ~ '^\(?[a-z_]+ IS NOT NULL\)?$')
    AND (
      (i.indkey[0] = ANY (f.conkey) AND i.indkey[0] <> COALESCE((SELECT attnum FROM pg_attribute WHERE attrelid = f.conrelid AND attname = 'company_id'), -1))
      OR (cardinality(f.conkey) = 1 AND i.indkey[0] = f.conkey[1])
      OR (i.indkey[0] = (SELECT attnum FROM pg_attribute WHERE attrelid = f.conrelid AND attname = 'company_id') AND i.indnkeyatts >= 2 AND i.indkey[1] = ANY (f.conkey))
    )
)
ORDER BY 1, 2
$$;

DO $$
DECLARE
    g record;
    idx text;
    cols text;
    nn text;
BEGIN
    FOR g IN SELECT * FROM lab_fk_gaps() LOOP
        idx := g.table_name || '_' || COALESCE(NULLIF(array_to_string(array_remove(g.columns, 'company_id'), '_'), ''), 'company_id') || '_fk_idx';
        IF length(idx) > 63 THEN
            idx := left(idx, 50) || '_' || left(md5(idx), 8) || '_fk_idx';
        END IF;
        cols := (SELECT string_agg(quote_ident(c), ', ') FROM unnest(g.columns) c);
        nn   := (SELECT string_agg(quote_ident(c) || ' IS NOT NULL', ' AND ') FROM unnest(array_remove(g.columns, 'company_id')) c);
        EXECUTE format('CREATE INDEX IF NOT EXISTS %I ON %s (%s)%s', idx, g.table_name, cols, CASE WHEN g.nullable THEN ' WHERE ' || nn ELSE '' END);
    END LOOP;
END $$;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND indexname LIKE '%\_fk\_idx' LOOP
        EXECUTE format('DROP INDEX IF EXISTS %I', r.indexname);
    END LOOP;
END $$;
DROP FUNCTION IF EXISTS lab_fk_gaps();
SQL);
    }
};
