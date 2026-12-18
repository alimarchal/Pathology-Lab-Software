<?php

use App\Support\Rbac\DefaultRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Clinical sign-off, enforced in code.
//  * reference_ranges keeps `condition = 'needs_review'` as its review status (NULL = reviewed); narrative_templates keeps review_status.
//    Both are now invalidated by the DATABASE for exactly the rows whose clinical content changed (no code path can edit a reviewed range
//    and keep the stamp), and only those rows.
//  * clinical_signoffs: append-only company record of each sign-off (who, when, scope, hash of the catalog scope, note).
//  * reference_ranges.context: 'general' (everything that exists today) or 'pregnancy' (structure only, no values are shipped).
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE clinical_signoffs (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    scope varchar(12) NOT NULL CHECK (scope IN ('all','department','unassigned')),
    department_id uuid,
    signed_by uuid NOT NULL,
    signed_at timestamptz NOT NULL DEFAULT now(),
    catalog_hash char(32) NOT NULL,
    ranges_signed integer NOT NULL DEFAULT 0 CHECK (ranges_signed >= 0),
    templates_signed integer NOT NULL DEFAULT 0 CHECK (templates_signed >= 0),
    note varchar(500),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, signed_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, department_id) REFERENCES departments (company_id, id),
    CHECK ((scope = 'department') = (department_id IS NOT NULL))
);
CREATE INDEX clinical_signoffs_recent_idx ON clinical_signoffs (company_id, signed_at DESC);
CREATE INDEX clinical_signoffs_signed_by_idx ON clinical_signoffs (company_id, signed_by);
CREATE INDEX clinical_signoffs_department_idx ON clinical_signoffs (company_id, department_id) WHERE department_id IS NOT NULL;
CREATE TRIGGER clinical_signoffs_immutable BEFORE UPDATE OR DELETE ON clinical_signoffs FOR EACH ROW EXECUTE FUNCTION ledger_immutable();

-- range context: a pregnancy range is a separate band of the same parameter. No pregnancy values ship (docs/clinical/pregnancy-ranges.md).
ALTER TABLE reference_ranges ADD COLUMN context varchar(12) NOT NULL DEFAULT 'general' CHECK (context IN ('general','pregnancy'));
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'reference_ranges_no_overlap') THEN
        ALTER TABLE reference_ranges DROP CONSTRAINT reference_ranges_no_overlap;
        ALTER TABLE reference_ranges ADD CONSTRAINT reference_ranges_no_overlap EXCLUDE USING gist (
            (parameter_id::text) WITH =, sex WITH =, context WITH =,
            int4range(age_min_days, COALESCE(age_max_days, 2147483647), '[)') WITH &&,
            daterange(effective_from, effective_to, '[)') WITH &&
        ) WHERE (deleted_at IS NULL);
    END IF;
END $$;

-- A reviewed range whose clinical content changes goes back to needs_review (verified or not), unless the same statement re-signs it
-- (a new reviewed_at). Only the changed row is affected.
CREATE OR REPLACE FUNCTION reference_ranges_reset_verified() RETURNS trigger AS $$
BEGIN
    IF (OLD.verified_from_primary_source OR OLD.condition IS DISTINCT FROM 'needs_review') AND (
        NEW.sex IS DISTINCT FROM OLD.sex OR NEW.age_min_days IS DISTINCT FROM OLD.age_min_days OR NEW.age_max_days IS DISTINCT FROM OLD.age_max_days
        OR NEW.low IS DISTINCT FROM OLD.low OR NEW.high IS DISTINCT FROM OLD.high
        OR NEW.critical_low IS DISTINCT FROM OLD.critical_low OR NEW.critical_high IS DISTINCT FROM OLD.critical_high
        OR NEW.text_range IS DISTINCT FROM OLD.text_range OR NEW.method_id IS DISTINCT FROM OLD.method_id OR NEW.context IS DISTINCT FROM OLD.context
        OR NEW.effective_from IS DISTINCT FROM OLD.effective_from OR NEW.effective_to IS DISTINCT FROM OLD.effective_to)
       AND NEW.reviewed_at IS NOT DISTINCT FROM OLD.reviewed_at THEN
        NEW.verified_from_primary_source := false;
        NEW.condition := 'needs_review';
        NEW.reviewed_by := NULL;
        NEW.reviewed_at := NULL;
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

-- Same rule for a narrative template that a person signed off: wording changes (template or any section) put it back to needs_review.
CREATE OR REPLACE FUNCTION narrative_templates_reset_review() RETURNS trigger AS $$
BEGIN
    IF OLD.review_status = 'reviewed' AND OLD.reviewed_by IS NOT NULL AND (
        NEW.name IS DISTINCT FROM OLD.name OR NEW.description IS DISTINCT FROM OLD.description OR NEW.impression_default IS DISTINCT FROM OLD.impression_default
        OR NEW.recommendation_default IS DISTINCT FROM OLD.recommendation_default OR NEW.language IS DISTINCT FROM OLD.language OR NEW.modality IS DISTINCT FROM OLD.modality)
       AND NEW.reviewed_at IS NOT DISTINCT FROM OLD.reviewed_at THEN
        NEW.review_status := 'needs_review';
        NEW.reviewed_by := NULL;
        NEW.reviewed_at := NULL;
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER narrative_templates_reset_review BEFORE UPDATE ON narrative_templates FOR EACH ROW EXECUTE FUNCTION narrative_templates_reset_review();

CREATE OR REPLACE FUNCTION narrative_sections_reset_review() RETURNS trigger AS $$
DECLARE tid uuid;
BEGIN
    tid := CASE WHEN TG_OP = 'DELETE' THEN OLD.template_id ELSE NEW.template_id END;
    UPDATE narrative_templates SET review_status = 'needs_review', reviewed_by = NULL, reviewed_at = NULL, updated_at = now()
    WHERE id = tid AND review_status = 'reviewed' AND reviewed_by IS NOT NULL;
    RETURN NULL;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER narrative_sections_reset_review AFTER INSERT OR UPDATE OR DELETE ON narrative_template_sections FOR EACH ROW EXECUTE FUNCTION narrative_sections_reset_review();
SQL);

        DefaultRoles::upgradeExisting(null, createMissing: false);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS narrative_sections_reset_review ON narrative_template_sections;
DROP FUNCTION IF EXISTS narrative_sections_reset_review();
DROP TRIGGER IF EXISTS narrative_templates_reset_review ON narrative_templates;
DROP FUNCTION IF EXISTS narrative_templates_reset_review();
CREATE OR REPLACE FUNCTION reference_ranges_reset_verified() RETURNS trigger AS $$
BEGIN
    IF OLD.verified_from_primary_source AND (
        NEW.sex IS DISTINCT FROM OLD.sex OR NEW.age_min_days IS DISTINCT FROM OLD.age_min_days OR NEW.age_max_days IS DISTINCT FROM OLD.age_max_days
        OR NEW.low IS DISTINCT FROM OLD.low OR NEW.high IS DISTINCT FROM OLD.high
        OR NEW.critical_low IS DISTINCT FROM OLD.critical_low OR NEW.critical_high IS DISTINCT FROM OLD.critical_high
        OR NEW.text_range IS DISTINCT FROM OLD.text_range OR NEW.method_id IS DISTINCT FROM OLD.method_id
        OR NEW.effective_from IS DISTINCT FROM OLD.effective_from OR NEW.effective_to IS DISTINCT FROM OLD.effective_to) THEN
        NEW.verified_from_primary_source := false;
        NEW.condition := 'needs_review';
        NEW.reviewed_by := NULL;
        NEW.reviewed_at := NULL;
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'reference_ranges_no_overlap') THEN
        ALTER TABLE reference_ranges DROP CONSTRAINT reference_ranges_no_overlap;
        ALTER TABLE reference_ranges ADD CONSTRAINT reference_ranges_no_overlap EXCLUDE USING gist (
            (parameter_id::text) WITH =, sex WITH =,
            int4range(age_min_days, COALESCE(age_max_days, 2147483647), '[)') WITH &&,
            daterange(effective_from, effective_to, '[)') WITH &&
        ) WHERE (deleted_at IS NULL);
    END IF;
END $$;
ALTER TABLE reference_ranges DROP COLUMN IF EXISTS context;
DROP TABLE IF EXISTS clinical_signoffs;
SQL);
    }
};
