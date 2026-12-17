<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw PostgreSQL DDL (composite tenant FKs, CHECKs, partial indexes). Each migration is one transaction.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Shared guard for ledger-style tables (coupon_redemptions, critical_notifications ...): row updates/deletes are refused.
-- Partition maintenance / retention is DDL and does not fire row triggers.
CREATE OR REPLACE FUNCTION ledger_immutable() RETURNS trigger LANGUAGE plpgsql AS $fn$
BEGIN
    RAISE EXCEPTION '% is append-only (% blocked)', TG_TABLE_NAME, TG_OP USING ERRCODE = 'restrict_violation';
END
$fn$;

-- Test kind: lab (analyte grid) | imaging | narrative (structured template report). Orders/billing are shared; only the result sheet differs.
ALTER TABLE tests ADD COLUMN kind varchar(10) NOT NULL DEFAULT 'lab' CHECK (kind IN ('lab','imaging','narrative'));
CREATE INDEX tests_kind_idx ON tests (company_id, kind) WHERE kind <> 'lab' AND deleted_at IS NULL;

-- Prefilled normal text for QUALITATIVE parameters only. Numeric / formula analytes can never carry a default (patient safety).
ALTER TABLE test_parameters
    ADD COLUMN allow_default boolean NOT NULL DEFAULT false,
    ADD COLUMN default_value varchar(500),
    ADD CONSTRAINT test_parameters_default_chk CHECK (NOT allow_default OR (default_value IS NOT NULL AND length(btrim(default_value)) > 0)),
    ADD CONSTRAINT test_parameters_default_qualitative_chk CHECK (NOT allow_default OR (kind = 'parameter' AND result_type IN ('text','option')));

-- Raw inbound analyzer traffic. payload is PHI (patient ids/names in HL7/ASTM) and is stored with the Laravel `encrypted` cast;
-- payload_sha256 (of the plaintext) makes re-delivery idempotent per instrument.
-- SCALING: grows with every run; plan = monthly RANGE partition on received_at when > ~50M rows (nothing references it except results/queue by id).
CREATE TABLE analyzer_messages (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    instrument_id uuid NOT NULL,
    protocol varchar(8) NOT NULL CHECK (protocol IN ('hl7','astm','file','api')),
    external_message_id varchar(80),
    run_id varchar(60),
    sample_barcode varchar(60),
    payload text NOT NULL,
    payload_sha256 char(64) NOT NULL,
    status varchar(10) NOT NULL DEFAULT 'received' CHECK (status IN ('received','processed','partial','failed','duplicate','discarded')),
    results_created smallint NOT NULL DEFAULT 0 CHECK (results_created >= 0),
    results_queued smallint NOT NULL DEFAULT 0 CHECK (results_queued >= 0),
    error text,
    received_at timestamptz NOT NULL DEFAULT now(),
    processed_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, instrument_id) REFERENCES instruments (company_id, id),
    CHECK ((status IN ('received')) = (processed_at IS NULL))
);
CREATE UNIQUE INDEX analyzer_messages_dedupe_uq ON analyzer_messages (instrument_id, payload_sha256);
CREATE INDEX analyzer_messages_branch_idx ON analyzer_messages (company_id, branch_id, received_at DESC);
CREATE INDEX analyzer_messages_pending_idx ON analyzer_messages (company_id, received_at) WHERE status IN ('received','failed','partial');
CREATE INDEX analyzer_messages_barcode_idx ON analyzer_messages (company_id, sample_barcode) WHERE sample_barcode IS NOT NULL;

-- Mapped values that need a human: unknown analyzer code, unmatched sample, instrument flag, out-of-range, delta-check failure.
CREATE TABLE analyzer_review_queue (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    analyzer_message_id uuid NOT NULL,
    instrument_id uuid NOT NULL,
    sample_id uuid,
    parameter_id uuid,
    analyzer_code varchar(40) NOT NULL,
    value_text varchar(2000),
    value_numeric numeric(18,6),
    unit varchar(30),
    raw_flag varchar(20),
    reason varchar(20) NOT NULL CHECK (reason IN ('unmapped_code','unmatched_sample','flagged','out_of_range','delta_fail','duplicate','invalid_value')),
    status varchar(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','accepted','rejected')),
    resolved_result_id uuid,
    resolved_by uuid,
    resolved_at timestamptz,
    resolution_note varchar(500),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, analyzer_message_id) REFERENCES analyzer_messages (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, instrument_id) REFERENCES instruments (company_id, id),
    FOREIGN KEY (company_id, sample_id) REFERENCES samples (company_id, id),
    FOREIGN KEY (company_id, parameter_id) REFERENCES test_parameters (company_id, id),
    CHECK ((status = 'pending') = (resolved_at IS NULL)),
    CHECK ((resolved_at IS NULL) = (resolved_by IS NULL)),
    CHECK (status <> 'accepted' OR resolved_result_id IS NOT NULL)
);
CREATE INDEX analyzer_review_open_idx ON analyzer_review_queue (company_id, branch_id, created_at) WHERE status = 'pending';
CREATE INDEX analyzer_review_message_idx ON analyzer_review_queue (company_id, analyzer_message_id);
CREATE INDEX analyzer_review_instrument_idx ON analyzer_review_queue (company_id, instrument_id);
CREATE INDEX analyzer_review_sample_idx ON analyzer_review_queue (company_id, sample_id) WHERE sample_id IS NOT NULL;
CREATE INDEX analyzer_review_parameter_idx ON analyzer_review_queue (company_id, parameter_id) WHERE parameter_id IS NOT NULL;
CREATE INDEX analyzer_review_result_idx ON analyzer_review_queue (company_id, resolved_result_id) WHERE resolved_result_id IS NOT NULL;
CREATE INDEX analyzer_review_resolved_by_idx ON analyzer_review_queue (resolved_by) WHERE resolved_by IS NOT NULL;

-- Result-sheet support. source/instrument_run_id say where a value came from; is_default_value marks a prefilled default that
-- must stay `draft` until the technician confirms the section (defaults_confirmed_*). previous_result_id/delta_* are a SNAPSHOT of
-- the delta check made at entry time (the last approved value of the same parameter for the same patient).
ALTER TABLE results
    ADD COLUMN source varchar(10) NOT NULL DEFAULT 'manual' CHECK (source IN ('manual','analyzer','imported')),
    ADD COLUMN instrument_run_id varchar(60),
    ADD COLUMN analyzer_message_id uuid,
    ADD COLUMN is_default_value boolean NOT NULL DEFAULT false,
    ADD COLUMN defaults_confirmed_by uuid,
    ADD COLUMN defaults_confirmed_at timestamptz,
    ADD COLUMN previous_result_id uuid,
    ADD COLUMN delta_percent numeric(9,2),
    ADD COLUMN delta_flag boolean NOT NULL DEFAULT false,
    ADD CONSTRAINT results_defaults_confirmed_pair_chk CHECK ((defaults_confirmed_by IS NULL) = (defaults_confirmed_at IS NULL)),
    ADD CONSTRAINT results_default_must_be_confirmed_chk CHECK (NOT is_default_value OR status IN ('pending','draft') OR defaults_confirmed_at IS NOT NULL),
    ADD CONSTRAINT results_analyzer_instrument_chk CHECK (source <> 'analyzer' OR instrument_id IS NOT NULL),
    ADD CONSTRAINT results_critical_call_before_release_chk CHECK (NOT is_critical OR status NOT IN ('approved','amended') OR critical_notified_at IS NOT NULL),
    ADD CONSTRAINT results_previous_not_self_chk CHECK (previous_result_id IS NULL OR previous_result_id <> id),
    ADD CONSTRAINT results_analyzer_message_fk FOREIGN KEY (company_id, analyzer_message_id) REFERENCES analyzer_messages (company_id, id),
    ADD CONSTRAINT results_previous_result_fk FOREIGN KEY (company_id, previous_result_id) REFERENCES results (company_id, id),
    ADD CONSTRAINT results_defaults_confirmed_by_user_fk FOREIGN KEY (company_id, defaults_confirmed_by) REFERENCES users (company_id, id);
CREATE INDEX results_analyzer_message_idx ON results (company_id, analyzer_message_id) WHERE analyzer_message_id IS NOT NULL;
CREATE INDEX results_previous_idx ON results (company_id, previous_result_id) WHERE previous_result_id IS NOT NULL;
CREATE INDEX results_defaults_confirmed_by_idx ON results (defaults_confirmed_by) WHERE defaults_confirmed_by IS NOT NULL;
-- the "confirm section" worklist: prefilled drafts only
CREATE INDEX results_draft_idx ON results (company_id, order_item_id) WHERE status = 'draft';
-- delta-check hot path (approved history of one parameter, newest first): results_trend_idx already covers (company_id, parameter_id, entered_at DESC).
ALTER TABLE analyzer_review_queue ADD CONSTRAINT analyzer_review_resolved_result_fk FOREIGN KEY (company_id, resolved_result_id) REFERENCES results (company_id, id);
ALTER TABLE analyzer_review_queue ADD CONSTRAINT analyzer_review_resolved_by_user_fk FOREIGN KEY (company_id, resolved_by) REFERENCES users (company_id, id);
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP INDEX IF EXISTS results_draft_idx;
ALTER TABLE results
    DROP CONSTRAINT IF EXISTS results_defaults_confirmed_pair_chk,
    DROP CONSTRAINT IF EXISTS results_default_must_be_confirmed_chk,
    DROP CONSTRAINT IF EXISTS results_analyzer_instrument_chk,
    DROP CONSTRAINT IF EXISTS results_critical_call_before_release_chk,
    DROP CONSTRAINT IF EXISTS results_previous_not_self_chk,
    DROP CONSTRAINT IF EXISTS results_analyzer_message_fk,
    DROP CONSTRAINT IF EXISTS results_previous_result_fk,
    DROP CONSTRAINT IF EXISTS results_defaults_confirmed_by_user_fk,
    DROP COLUMN IF EXISTS source, DROP COLUMN IF EXISTS instrument_run_id, DROP COLUMN IF EXISTS analyzer_message_id,
    DROP COLUMN IF EXISTS is_default_value, DROP COLUMN IF EXISTS defaults_confirmed_by, DROP COLUMN IF EXISTS defaults_confirmed_at,
    DROP COLUMN IF EXISTS previous_result_id, DROP COLUMN IF EXISTS delta_percent, DROP COLUMN IF EXISTS delta_flag;
DROP TABLE IF EXISTS analyzer_review_queue CASCADE;
DROP TABLE IF EXISTS analyzer_messages CASCADE;
ALTER TABLE test_parameters
    DROP CONSTRAINT IF EXISTS test_parameters_default_chk,
    DROP CONSTRAINT IF EXISTS test_parameters_default_qualitative_chk,
    DROP COLUMN IF EXISTS allow_default, DROP COLUMN IF EXISTS default_value;
ALTER TABLE tests DROP COLUMN IF EXISTS kind;
DROP FUNCTION IF EXISTS ledger_immutable();
SQL);
    }
};
