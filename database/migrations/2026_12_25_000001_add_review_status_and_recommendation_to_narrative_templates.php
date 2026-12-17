<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Seeded narrative templates (database/seeders/Narrative) are draft wording that a radiologist / pathologist must sign off, exactly like the
// seeded reference ranges (reference_ranges.condition = 'needs_review'). Templates a lab creates itself default to 'reviewed'.
// seed_hash = fingerprint of the seeded content: `lab:seed-catalog --refresh` replaces a template only while its live content still matches it
// (i.e. nobody has edited it). recommendation_default pre-fills the report's recommendation field (narrative_results.recommendation) when a report is started.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE narrative_templates
    ADD COLUMN recommendation_default text,
    ADD COLUMN review_status varchar(12) NOT NULL DEFAULT 'reviewed',
    ADD COLUMN reviewed_by uuid,
    ADD COLUMN reviewed_at timestamptz,
    ADD COLUMN seed_hash varchar(64);
ALTER TABLE narrative_templates ADD CONSTRAINT narrative_templates_review_status_chk CHECK (review_status IN ('needs_review','reviewed'));
ALTER TABLE narrative_templates ADD CONSTRAINT narrative_templates_review_pair_chk CHECK ((reviewed_by IS NULL) = (reviewed_at IS NULL));
ALTER TABLE narrative_templates ADD CONSTRAINT narrative_templates_reviewed_by_user_fk FOREIGN KEY (company_id, reviewed_by) REFERENCES users (company_id, id);
CREATE INDEX narrative_templates_reviewed_by_idx ON narrative_templates (reviewed_by) WHERE reviewed_by IS NOT NULL;
CREATE INDEX narrative_templates_needs_review_idx ON narrative_templates (company_id, modality) WHERE review_status = 'needs_review' AND deleted_at IS NULL;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP INDEX IF EXISTS narrative_templates_needs_review_idx;
DROP INDEX IF EXISTS narrative_templates_reviewed_by_idx;
ALTER TABLE narrative_templates DROP CONSTRAINT IF EXISTS narrative_templates_reviewed_by_user_fk, DROP CONSTRAINT IF EXISTS narrative_templates_review_pair_chk, DROP CONSTRAINT IF EXISTS narrative_templates_review_status_chk,
    DROP COLUMN IF EXISTS seed_hash, DROP COLUMN IF EXISTS reviewed_at, DROP COLUMN IF EXISTS reviewed_by, DROP COLUMN IF EXISTS review_status, DROP COLUMN IF EXISTS recommendation_default;
SQL);
    }
};
