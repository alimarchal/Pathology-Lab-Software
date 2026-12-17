<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw PostgreSQL DDL (composite tenant FKs, CHECKs, partial indexes). Each migration is one transaction.
// NAME NOTE: `report_templates` already exists and means the PRINT LAYOUT (paper, header/footer); the structured-narrative
// engine therefore lives in narrative_templates / narrative_template_sections to avoid two meanings for one table.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- A narrative template = ordered sections (title, "normal" default text, field type) + a default impression.
-- Seeded clinical content is reviewed by a radiologist/pathologist before use (docs/catalog-review-checklist.md).
CREATE TABLE narrative_templates (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    department_id uuid,
    code varchar(40) NOT NULL,
    name varchar(150) NOT NULL,
    modality varchar(15) NOT NULL DEFAULT 'other' CHECK (modality IN ('ultrasound','xray','ecg','echo','doppler','ct','mri','histopathology','cytology','other')),
    description text,
    impression_default text,
    language varchar(5) NOT NULL DEFAULT 'en' CHECK (language IN ('en','ur','en_ur')),
    version integer NOT NULL DEFAULT 1 CHECK (version >= 1),
    sort_order integer NOT NULL DEFAULT 0,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, department_id) REFERENCES departments (company_id, id)
);
CREATE UNIQUE INDEX narrative_templates_code_uq ON narrative_templates (company_id, lower(code)) WHERE deleted_at IS NULL;
CREATE INDEX narrative_templates_department_idx ON narrative_templates (company_id, department_id, sort_order) WHERE deleted_at IS NULL;

CREATE TABLE narrative_template_sections (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    template_id uuid NOT NULL,
    key varchar(40) NOT NULL,
    title varchar(150) NOT NULL,
    default_text text,
    field_type varchar(12) NOT NULL DEFAULT 'text' CHECK (field_type IN ('text','rich_text','measurement','select','table')),
    unit varchar(30),
    options jsonb,
    normal_low numeric(14,4),
    normal_high numeric(14,4),
    sort_order integer NOT NULL DEFAULT 0,
    required boolean NOT NULL DEFAULT false,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, template_id) REFERENCES narrative_templates (company_id, id) ON DELETE CASCADE,
    CHECK (options IS NULL OR jsonb_typeof(options) IN ('array','object')),
    CHECK (field_type <> 'select' OR options IS NOT NULL),
    CHECK (unit IS NULL OR field_type IN ('measurement','table')),
    CHECK (normal_low IS NULL OR normal_high IS NULL OR normal_high >= normal_low),
    CHECK (key ~ '^[a-z0-9_]+$')
);
CREATE UNIQUE INDEX narrative_template_sections_key_uq ON narrative_template_sections (template_id, key);
CREATE INDEX narrative_template_sections_order_idx ON narrative_template_sections (company_id, template_id, sort_order);

-- a test of kind imaging|narrative points at its default template
ALTER TABLE tests
    ADD COLUMN narrative_template_id uuid,
    ADD CONSTRAINT tests_narrative_template_fk FOREIGN KEY (company_id, narrative_template_id) REFERENCES narrative_templates (company_id, id),
    ADD CONSTRAINT tests_narrative_kind_chk CHECK (narrative_template_id IS NULL OR kind <> 'lab');
CREATE INDEX tests_narrative_template_idx ON tests (company_id, narrative_template_id) WHERE narrative_template_id IS NOT NULL;

-- One narrative report per order line (branch is reached through order_item -> order, like results).
-- `sections` is a SNAPSHOT: [{key,title,field_type,unit,value,...}] copied from the template when the report is started, so editing the
-- template later never changes a printed report. Corrections after release go through narrative_result_amendments.
CREATE TABLE narrative_results (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    order_item_id uuid NOT NULL,
    narrative_template_id uuid,
    template_version integer,
    sections jsonb NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(sections) = 'array'),
    impression text,
    recommendation text,
    is_critical boolean NOT NULL DEFAULT false,
    critical_notified_at timestamptz,
    status varchar(10) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','entered','verified','approved','amended')),
    entered_by uuid,   entered_at timestamptz,
    verified_by uuid,  verified_at timestamptz,
    approved_by uuid,  approved_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    UNIQUE (order_item_id),
    FOREIGN KEY (company_id, order_item_id) REFERENCES order_items (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, narrative_template_id) REFERENCES narrative_templates (company_id, id),
    CHECK (status = 'draft' OR (entered_by IS NOT NULL AND entered_at IS NOT NULL AND length(btrim(coalesce(impression, ''))) > 0)),
    CHECK (status NOT IN ('verified','approved','amended') OR (verified_by IS NOT NULL AND verified_at IS NOT NULL)),
    CHECK (status NOT IN ('approved','amended') OR (approved_by IS NOT NULL AND approved_at IS NOT NULL)),
    -- a critical finding needs a documented call before it can be released
    CHECK (NOT is_critical OR status NOT IN ('approved','amended') OR critical_notified_at IS NOT NULL)
);
CREATE INDEX narrative_results_template_idx ON narrative_results (company_id, narrative_template_id) WHERE narrative_template_id IS NOT NULL;
CREATE INDEX narrative_results_queue_idx ON narrative_results (company_id, status, entered_at) WHERE status IN ('draft','entered','verified');
CREATE INDEX narrative_results_entered_by_idx ON narrative_results (entered_by) WHERE entered_by IS NOT NULL;
CREATE INDEX narrative_results_verified_by_idx ON narrative_results (verified_by) WHERE verified_by IS NOT NULL;
CREATE INDEX narrative_results_approved_by_idx ON narrative_results (approved_by) WHERE approved_by IS NOT NULL;
CREATE INDEX narrative_results_critical_idx ON narrative_results (company_id, entered_at) WHERE is_critical AND critical_notified_at IS NULL;

-- Released content is frozen: sections/impression can only change together with a move to `amended`.
CREATE OR REPLACE FUNCTION narrative_results_freeze() RETURNS trigger LANGUAGE plpgsql AS $fn$
BEGIN
    IF OLD.status IN ('approved','amended')
       AND (NEW.sections IS DISTINCT FROM OLD.sections OR NEW.impression IS DISTINCT FROM OLD.impression OR NEW.recommendation IS DISTINCT FROM OLD.recommendation)
       AND NEW.status <> 'amended' THEN
        RAISE EXCEPTION 'released narrative report % can only be changed through an amendment', OLD.id USING ERRCODE = 'restrict_violation';
    END IF;
    RETURN NEW;
END
$fn$;
CREATE TRIGGER narrative_results_freeze_trg BEFORE UPDATE ON narrative_results FOR EACH ROW EXECUTE FUNCTION narrative_results_freeze();

CREATE TABLE narrative_result_amendments (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    narrative_result_id uuid NOT NULL,
    old_sections jsonb NOT NULL, old_impression text, old_recommendation text,
    new_sections jsonb NOT NULL, new_impression text, new_recommendation text,
    reason varchar(500) NOT NULL,
    amended_by uuid NOT NULL,
    amended_at timestamptz NOT NULL DEFAULT now(),
    approved_by uuid,
    approved_at timestamptz,
    FOREIGN KEY (company_id, narrative_result_id) REFERENCES narrative_results (company_id, id),
    CHECK (length(btrim(reason)) > 0),
    CHECK ((approved_by IS NULL) = (approved_at IS NULL))
);
CREATE INDEX narrative_result_amendments_result_idx ON narrative_result_amendments (company_id, narrative_result_id, amended_at DESC);
CREATE INDEX narrative_result_amendments_amended_by_idx ON narrative_result_amendments (amended_by);
CREATE INDEX narrative_result_amendments_approved_by_idx ON narrative_result_amendments (approved_by) WHERE approved_by IS NOT NULL;
CREATE TRIGGER narrative_result_amendments_immutable BEFORE UPDATE OR DELETE ON narrative_result_amendments FOR EACH ROW EXECUTE FUNCTION ledger_immutable();

-- Critical-value call log: who called whom, when, outcome and read-back. One row per attempt; append-only.
-- results.critical_notified_* stays as the summary of the successful call.
CREATE TABLE critical_notifications (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    result_id uuid,
    narrative_result_id uuid,
    called_by uuid NOT NULL,
    called_at timestamptz NOT NULL DEFAULT now(),
    called_to_name varchar(150) NOT NULL CHECK (length(btrim(called_to_name)) > 0),
    called_to_role varchar(10) NOT NULL CHECK (called_to_role IN ('physician','nurse','patient','relative','other')),
    called_to_contact varchar(60),
    outcome varchar(10) NOT NULL DEFAULT 'reached' CHECK (outcome IN ('reached','no_answer','voicemail','refused')),
    read_back_confirmed boolean NOT NULL DEFAULT false,
    read_back_at timestamptz,
    notes varchar(500),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, result_id) REFERENCES results (company_id, id),
    FOREIGN KEY (company_id, narrative_result_id) REFERENCES narrative_results (company_id, id),
    FOREIGN KEY (company_id, called_by) REFERENCES users (company_id, id),
    CHECK (num_nonnulls(result_id, narrative_result_id) = 1),
    CHECK (read_back_confirmed = (read_back_at IS NOT NULL)),
    CHECK (outcome <> 'reached' OR read_back_confirmed)
);
CREATE INDEX critical_notifications_result_idx ON critical_notifications (company_id, result_id, called_at DESC) WHERE result_id IS NOT NULL;
CREATE INDEX critical_notifications_narrative_idx ON critical_notifications (company_id, narrative_result_id, called_at DESC) WHERE narrative_result_id IS NOT NULL;
CREATE INDEX critical_notifications_called_by_idx ON critical_notifications (called_by);
CREATE TRIGGER critical_notifications_immutable BEFORE UPDATE OR DELETE ON critical_notifications FOR EACH ROW EXECUTE FUNCTION ledger_immutable();

ALTER TABLE narrative_results ADD CONSTRAINT narrative_results_entered_by_user_fk FOREIGN KEY (company_id, entered_by) REFERENCES users (company_id, id);
ALTER TABLE narrative_results ADD CONSTRAINT narrative_results_verified_by_user_fk FOREIGN KEY (company_id, verified_by) REFERENCES users (company_id, id);
ALTER TABLE narrative_results ADD CONSTRAINT narrative_results_approved_by_user_fk FOREIGN KEY (company_id, approved_by) REFERENCES users (company_id, id);
ALTER TABLE narrative_result_amendments ADD CONSTRAINT narrative_result_amendments_amended_by_user_fk FOREIGN KEY (company_id, amended_by) REFERENCES users (company_id, id);
ALTER TABLE narrative_result_amendments ADD CONSTRAINT narrative_result_amendments_approved_by_user_fk FOREIGN KEY (company_id, approved_by) REFERENCES users (company_id, id);

-- Images (US frames, X-ray, ECG strip) reuse the polymorphic attachments table: collection 'images', ordered, with a caption.
ALTER TABLE attachments
    ADD COLUMN caption varchar(255),
    ADD COLUMN sort_order integer NOT NULL DEFAULT 0,
    ADD COLUMN is_encrypted boolean NOT NULL DEFAULT false;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE attachments DROP COLUMN IF EXISTS caption, DROP COLUMN IF EXISTS sort_order, DROP COLUMN IF EXISTS is_encrypted;
DROP TABLE IF EXISTS critical_notifications CASCADE;
DROP TABLE IF EXISTS narrative_result_amendments CASCADE;
DROP TABLE IF EXISTS narrative_results CASCADE;
DROP FUNCTION IF EXISTS narrative_results_freeze();
ALTER TABLE tests DROP CONSTRAINT IF EXISTS tests_narrative_kind_chk, DROP CONSTRAINT IF EXISTS tests_narrative_template_fk, DROP COLUMN IF EXISTS narrative_template_id;
DROP TABLE IF EXISTS narrative_template_sections CASCADE;
DROP TABLE IF EXISTS narrative_templates CASCADE;
SQL);
    }
};
