<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Default ("normal") section text is NOT a result until the reporter confirms it. Per-section state lives in the sections snapshot
// (is_default, confirmed_by, confirmed_at, confirm_method); these columns record the report-level actions: the one-click "Insert normal
// impression" (never prefilled) and "Confirm all sections as normal". Both are also written to audit_logs (event custom, name in new_values.event).
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE narrative_results
    ADD COLUMN impression_source varchar(16),
    ADD COLUMN impression_inserted_by uuid,
    ADD COLUMN impression_inserted_at timestamptz,
    ADD COLUMN confirm_all_by uuid,
    ADD COLUMN confirm_all_at timestamptz;
ALTER TABLE narrative_results
    ADD CONSTRAINT narrative_results_impression_source_chk CHECK (impression_source IS NULL OR impression_source IN ('typed','normal_inserted')),
    ADD CONSTRAINT narrative_results_impression_inserted_pair_chk CHECK ((impression_inserted_by IS NULL) = (impression_inserted_at IS NULL)),
    ADD CONSTRAINT narrative_results_confirm_all_pair_chk CHECK ((confirm_all_by IS NULL) = (confirm_all_at IS NULL)),
    ADD CONSTRAINT narrative_results_impression_inserted_by_fk FOREIGN KEY (company_id, impression_inserted_by) REFERENCES users (company_id, id),
    ADD CONSTRAINT narrative_results_confirm_all_by_fk FOREIGN KEY (company_id, confirm_all_by) REFERENCES users (company_id, id);
CREATE INDEX narrative_results_impression_inserted_by_idx ON narrative_results (impression_inserted_by) WHERE impression_inserted_by IS NOT NULL;
CREATE INDEX narrative_results_confirm_all_by_idx ON narrative_results (confirm_all_by) WHERE confirm_all_by IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP INDEX IF EXISTS narrative_results_impression_inserted_by_idx;
DROP INDEX IF EXISTS narrative_results_confirm_all_by_idx;
ALTER TABLE narrative_results
    DROP CONSTRAINT IF EXISTS narrative_results_impression_source_chk,
    DROP CONSTRAINT IF EXISTS narrative_results_impression_inserted_pair_chk,
    DROP CONSTRAINT IF EXISTS narrative_results_confirm_all_pair_chk,
    DROP CONSTRAINT IF EXISTS narrative_results_impression_inserted_by_fk,
    DROP CONSTRAINT IF EXISTS narrative_results_confirm_all_by_fk,
    DROP COLUMN impression_source, DROP COLUMN impression_inserted_by, DROP COLUMN impression_inserted_at, DROP COLUMN confirm_all_by, DROP COLUMN confirm_all_at;
SQL);
    }
};
