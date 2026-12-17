<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Admin / back-office wave: who signed off a reference range, and when an analyzer key was last rotated.
// The "needs review" marker stays `reference_ranges.condition = 'needs_review'` (the seeder and checklist rely on it).
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE reference_ranges ADD COLUMN reviewed_by uuid, ADD COLUMN reviewed_at timestamptz;
ALTER TABLE reference_ranges ADD CONSTRAINT reference_ranges_reviewed_by_user_fk FOREIGN KEY (company_id, reviewed_by) REFERENCES users (company_id, id);
ALTER TABLE reference_ranges ADD CONSTRAINT reference_ranges_review_pair_chk CHECK ((reviewed_by IS NULL) = (reviewed_at IS NULL));
CREATE INDEX reference_ranges_reviewed_by_idx ON reference_ranges (reviewed_by);
-- the review queue and its counter: small partial index, only unsigned live ranges
CREATE INDEX reference_ranges_needs_review_idx ON reference_ranges (company_id, parameter_id) WHERE condition = 'needs_review' AND deleted_at IS NULL;
ALTER TABLE instruments ADD COLUMN api_key_rotated_at timestamptz;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE instruments DROP COLUMN IF EXISTS api_key_rotated_at;
DROP INDEX IF EXISTS reference_ranges_needs_review_idx;
DROP INDEX IF EXISTS reference_ranges_reviewed_by_idx;
ALTER TABLE reference_ranges DROP CONSTRAINT IF EXISTS reference_ranges_review_pair_chk, DROP CONSTRAINT IF EXISTS reference_ranges_reviewed_by_user_fk, DROP COLUMN IF EXISTS reviewed_at, DROP COLUMN IF EXISTS reviewed_by;
SQL);
    }
};
