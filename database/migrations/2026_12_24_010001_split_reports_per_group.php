<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw PostgreSQL DDL. One transaction.
// Decision 21.2: one visit = one invoice, but the printed report may be split. A report now belongs to a REPORT GROUP of its order:
//   'all'            the combined report (default; every existing report)
//   'dept:<uuid>'    one report per department
//   'item:<uuid>'    one report per ordered test (order_items.id)
// Exactly one FINAL report per (order, group); versions (amendments, partial -> complete) count per group. report_items freezes which
// order lines a report prints, so a later setting change never alters what an old report contains. ai_print freezes the accepted AI
// interpretation printed at the end of the report (locked: a re-render never picks up a newer analysis).
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE reports
    ADD COLUMN group_key varchar(80) NOT NULL DEFAULT 'all',
    ADD COLUMN group_label varchar(120),
    ADD COLUMN department_id uuid,
    ADD COLUMN ai_print jsonb,
    ADD CONSTRAINT reports_group_key_chk CHECK (group_key = 'all' OR group_key ~ '^(dept|item):[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'),
    ADD CONSTRAINT reports_department_fk FOREIGN KEY (company_id, department_id) REFERENCES departments (company_id, id);

ALTER TABLE reports DROP CONSTRAINT reports_order_id_version_key;
ALTER TABLE reports ADD CONSTRAINT reports_order_group_version_uq UNIQUE (order_id, group_key, version);

DROP INDEX reports_one_final_uq;
CREATE UNIQUE INDEX reports_one_final_per_group_uq ON reports (order_id, group_key) WHERE status = 'final';
CREATE INDEX reports_department_idx ON reports (company_id, department_id) WHERE department_id IS NOT NULL;

CREATE TABLE report_items (
    company_id uuid NOT NULL REFERENCES companies (id),
    report_id uuid NOT NULL,
    order_item_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (report_id, order_item_id),
    FOREIGN KEY (company_id, report_id) REFERENCES reports (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, order_item_id) REFERENCES order_items (company_id, id)
);
CREATE INDEX report_items_item_idx ON report_items (company_id, order_item_id);

-- existing reports are combined reports: they print every (non-cancelled) test line of their order
INSERT INTO report_items (company_id, report_id, order_item_id)
SELECT r.company_id, r.id, oi.id
FROM reports r JOIN order_items oi ON oi.company_id = r.company_id AND oi.order_id = r.order_id
WHERE oi.item_type = 'test' AND oi.status <> 'cancelled';
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS report_items;
DROP INDEX IF EXISTS reports_department_idx;
DROP INDEX IF EXISTS reports_one_final_per_group_uq;
DO $$ BEGIN
    IF EXISTS (SELECT 1 FROM reports WHERE group_key <> 'all') THEN
        RAISE EXCEPTION 'Split reports exist; merge or archive them before rolling this migration back.';
    END IF;
END $$;
CREATE UNIQUE INDEX reports_one_final_uq ON reports (order_id) WHERE status = 'final';
ALTER TABLE reports DROP CONSTRAINT IF EXISTS reports_order_group_version_uq;
ALTER TABLE reports ADD CONSTRAINT reports_order_id_version_key UNIQUE (order_id, version);
ALTER TABLE reports DROP CONSTRAINT IF EXISTS reports_department_fk, DROP CONSTRAINT IF EXISTS reports_group_key_chk,
    DROP COLUMN IF EXISTS ai_print, DROP COLUMN IF EXISTS department_id, DROP COLUMN IF EXISTS group_label, DROP COLUMN IF EXISTS group_key;
SQL);
    }
};
