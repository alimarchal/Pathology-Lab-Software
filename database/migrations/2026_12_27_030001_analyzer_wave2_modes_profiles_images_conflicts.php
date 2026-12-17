<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Analyzer wave 2 (addendum 27): per-instrument mode + department default, editable instrument profiles, machine images, manual-vs-machine conflicts,
// TCP listener settings. Raw PostgreSQL DDL like the rest of the schema: composite (company_id,id) tenant FKs, CHECKs, partial unique indexes.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Department default for how machine values are handled (an instrument may override it). manual_only = nothing is imported.
ALTER TABLE departments
    ADD COLUMN analyzer_mode varchar(20) NOT NULL DEFAULT 'manual_only'
        CONSTRAINT departments_analyzer_mode_chk CHECK (analyzer_mode IN ('manual_only','auto_import_review','auto_import_direct','off'));

-- Pictures print on the report automatically only when the test template says so (CBC histograms); otherwise the pathologist ticks them.
ALTER TABLE tests ADD COLUMN print_analyzer_images boolean NOT NULL DEFAULT false;

-- Editable instrument profiles (one set per company, seeded). A profile is a generic starting point for an analyzer FAMILY, never a certified driver.
CREATE TABLE analyzer_profiles (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    code varchar(40) NOT NULL,
    name varchar(150) NOT NULL,
    family varchar(20) NOT NULL CHECK (family IN ('haematology_3part','haematology_5part','biochemistry','immunoassay','electrolyte','urine_strip','urine_sediment','coagulation','blood_gas','ecg','ultrasound','microscope','other')),
    protocol varchar(8) NOT NULL DEFAULT 'hl7' CHECK (protocol IN ('hl7','astm','file')),
    image_kind varchar(20),
    description text,
    verify_note varchar(300) NOT NULL DEFAULT 'Generic template: verify every code against your analyzer''s interface specification before use.',
    is_system boolean NOT NULL DEFAULT false,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id)
);
CREATE UNIQUE INDEX analyzer_profiles_code_uq ON analyzer_profiles (company_id, lower(code)) WHERE deleted_at IS NULL;

-- A row is either a parameter map (parameter_code set) or an image-code map (image_kind set).
CREATE TABLE analyzer_profile_maps (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    profile_id uuid NOT NULL,
    analyzer_code varchar(40) NOT NULL,
    parameter_code varchar(30),
    test_code varchar(30),
    image_kind varchar(20),
    multiplier numeric(12,6) NOT NULL DEFAULT 1 CHECK (multiplier <> 0),
    label varchar(120),
    sort_order integer NOT NULL DEFAULT 0,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, profile_id) REFERENCES analyzer_profiles (company_id, id) ON DELETE CASCADE,
    CHECK ((parameter_code IS NULL) <> (image_kind IS NULL)),
    UNIQUE (profile_id, analyzer_code)
);

-- Instrument: mode (NULL = use the department default), profile, TCP listener, default image kind for picture-only devices (ECG, ultrasound, microscope).
ALTER TABLE instruments
    ADD COLUMN analyzer_mode varchar(20) CONSTRAINT instruments_analyzer_mode_chk CHECK (analyzer_mode IS NULL OR analyzer_mode IN ('manual_only','auto_import_review','auto_import_direct','off')),
    ADD COLUMN analyzer_mode_changed_at timestamptz,
    ADD COLUMN profile_id uuid,
    ADD COLUMN tcp_port integer CONSTRAINT instruments_tcp_port_chk CHECK (tcp_port IS NULL OR tcp_port BETWEEN 1024 AND 65535),
    ADD COLUMN tcp_allowed_ips varchar(255),
    ADD COLUMN image_kind varchar(20),
    ADD CONSTRAINT instruments_profile_fk FOREIGN KEY (company_id, profile_id) REFERENCES analyzer_profiles (company_id, id);
-- a TCP port belongs to exactly one instrument on this server
CREATE UNIQUE INDEX instruments_tcp_port_uq ON instruments (tcp_port) WHERE tcp_port IS NOT NULL AND deleted_at IS NULL;
CREATE INDEX instruments_profile_idx ON instruments (company_id, profile_id) WHERE profile_id IS NOT NULL;

-- Review queue: values of a review-mode instrument wait for one click.
ALTER TABLE analyzer_review_queue DROP CONSTRAINT analyzer_review_queue_reason_check;
ALTER TABLE analyzer_review_queue ADD CONSTRAINT analyzer_review_queue_reason_check
    CHECK (reason IN ('unmapped_code','unmatched_sample','flagged','out_of_range','delta_fail','duplicate','invalid_value','awaiting_review'));

ALTER TABLE analyzer_messages
    ADD COLUMN mode_applied varchar(20) CONSTRAINT analyzer_messages_mode_chk CHECK (mode_applied IS NULL OR mode_applied IN ('manual_only','auto_import_review','auto_import_direct','off')),
    ADD COLUMN images_stored smallint NOT NULL DEFAULT 0 CHECK (images_stored >= 0),
    ADD COLUMN images_rejected smallint NOT NULL DEFAULT 0 CHECK (images_rejected >= 0);

-- Machine pictures. The bytes live in attachments (private disk, S3 or local); this row is the clinical meaning of the picture.
CREATE TABLE analyzer_images (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    attachment_id uuid NOT NULL,
    instrument_id uuid NOT NULL,
    analyzer_message_id uuid,
    order_id uuid,
    order_item_id uuid,
    sample_id uuid,
    kind varchar(20) NOT NULL DEFAULT 'other' CHECK (kind IN ('wbc_histogram','rbc_histogram','plt_histogram','scattergram','urine_image','ecg','ultrasound','microscope','other')),
    label varchar(120),
    code varchar(60),
    barcode_hint varchar(80),
    match_status varchar(10) NOT NULL DEFAULT 'matched' CHECK (match_status IN ('matched','unmatched')),
    print_on_report boolean NOT NULL DEFAULT false,
    sort_order integer NOT NULL DEFAULT 0,
    source varchar(8) NOT NULL DEFAULT 'hl7' CHECK (source IN ('hl7','astm','file','api')),
    width integer, height integer,
    print_changed_by uuid, print_changed_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, attachment_id) REFERENCES attachments (company_id, id),
    FOREIGN KEY (company_id, instrument_id) REFERENCES instruments (company_id, id),
    FOREIGN KEY (company_id, analyzer_message_id) REFERENCES analyzer_messages (company_id, id) ON DELETE SET NULL (analyzer_message_id),
    FOREIGN KEY (company_id, order_id) REFERENCES orders (company_id, id),
    FOREIGN KEY (company_id, order_item_id) REFERENCES order_items (company_id, id),
    FOREIGN KEY (company_id, sample_id) REFERENCES samples (company_id, id),
    CHECK ((match_status = 'matched') = (order_id IS NOT NULL))
);
CREATE INDEX analyzer_images_order_idx ON analyzer_images (company_id, order_id) WHERE deleted_at IS NULL AND order_id IS NOT NULL;
CREATE INDEX analyzer_images_item_idx ON analyzer_images (company_id, order_item_id) WHERE deleted_at IS NULL AND order_item_id IS NOT NULL;
CREATE INDEX analyzer_images_unmatched_idx ON analyzer_images (company_id, branch_id, created_at) WHERE deleted_at IS NULL AND match_status = 'unmatched';
CREATE INDEX analyzer_images_message_idx ON analyzer_images (company_id, analyzer_message_id) WHERE analyzer_message_id IS NOT NULL;
CREATE INDEX analyzer_images_attachment_idx ON analyzer_images (company_id, attachment_id);

-- Manual value and machine value both exist for one parameter: the person chooses (audited). The result row holds the manual value until then.
CREATE TABLE result_conflicts (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    result_id uuid NOT NULL,
    order_item_id uuid NOT NULL,
    parameter_id uuid NOT NULL,
    manual_value varchar(2000),
    machine_value varchar(2000) NOT NULL,
    machine_unit varchar(30),
    machine_flag varchar(20),
    instrument_id uuid NOT NULL,
    analyzer_message_id uuid,
    run_id varchar(60),
    status varchar(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','resolved')),
    choice varchar(10) CHECK (choice IN ('manual','machine')),
    resolved_by uuid, resolved_at timestamptz,
    resolution_note varchar(500),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, result_id) REFERENCES results (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, order_item_id) REFERENCES order_items (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, parameter_id) REFERENCES test_parameters (company_id, id),
    FOREIGN KEY (company_id, instrument_id) REFERENCES instruments (company_id, id),
    FOREIGN KEY (company_id, analyzer_message_id) REFERENCES analyzer_messages (company_id, id) ON DELETE SET NULL (analyzer_message_id),
    FOREIGN KEY (company_id, resolved_by) REFERENCES users (company_id, id),
    CHECK ((status = 'pending') = (resolved_at IS NULL)),
    CHECK ((status = 'pending') = (choice IS NULL)),
    CHECK ((resolved_at IS NULL) = (resolved_by IS NULL))
);
-- at most one open question per result; a newer machine value updates it instead of piling up
CREATE UNIQUE INDEX result_conflicts_open_uq ON result_conflicts (result_id) WHERE status = 'pending';
CREATE INDEX result_conflicts_item_idx ON result_conflicts (company_id, order_item_id);
CREATE INDEX result_conflicts_open_idx ON result_conflicts (company_id, branch_id, created_at) WHERE status = 'pending';
CREATE INDEX result_conflicts_resolved_by_idx ON result_conflicts (resolved_by) WHERE resolved_by IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS result_conflicts CASCADE;
DROP TABLE IF EXISTS analyzer_images CASCADE;
ALTER TABLE analyzer_messages DROP COLUMN IF EXISTS images_rejected, DROP COLUMN IF EXISTS images_stored, DROP COLUMN IF EXISTS mode_applied;
DELETE FROM analyzer_review_queue WHERE reason = 'awaiting_review';
ALTER TABLE analyzer_review_queue DROP CONSTRAINT IF EXISTS analyzer_review_queue_reason_check;
ALTER TABLE analyzer_review_queue ADD CONSTRAINT analyzer_review_queue_reason_check CHECK (reason IN ('unmapped_code','unmatched_sample','flagged','out_of_range','delta_fail','duplicate','invalid_value'));
DROP INDEX IF EXISTS instruments_profile_idx;
DROP INDEX IF EXISTS instruments_tcp_port_uq;
ALTER TABLE instruments DROP CONSTRAINT IF EXISTS instruments_profile_fk, DROP COLUMN IF EXISTS image_kind, DROP COLUMN IF EXISTS tcp_allowed_ips, DROP COLUMN IF EXISTS tcp_port, DROP COLUMN IF EXISTS profile_id, DROP COLUMN IF EXISTS analyzer_mode_changed_at, DROP COLUMN IF EXISTS analyzer_mode;
DROP TABLE IF EXISTS analyzer_profile_maps CASCADE;
DROP TABLE IF EXISTS analyzer_profiles CASCADE;
ALTER TABLE tests DROP COLUMN IF EXISTS print_analyzer_images;
ALTER TABLE departments DROP COLUMN IF EXISTS analyzer_mode;
SQL);
    }
};
