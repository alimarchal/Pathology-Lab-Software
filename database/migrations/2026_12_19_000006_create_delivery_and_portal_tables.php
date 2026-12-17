<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw PostgreSQL DDL (composite tenant FKs, CHECKs, partial indexes). Each migration is one transaction.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Patients log in with an ordinary users row; account_type tells staff and patients apart (cheap flag, read on every request).
-- A patient user only ever sees records of its own patient (enforced by PortalPatientScope in the app + RBAC role "Patient").
ALTER TABLE users
    ADD COLUMN account_type varchar(7) NOT NULL DEFAULT 'staff' CHECK (account_type IN ('staff','patient')),
    ADD CONSTRAINT users_patient_requires_company_chk CHECK (account_type = 'staff' OR company_id IS NOT NULL);
CREATE INDEX users_patient_account_idx ON users (company_id) WHERE account_type = 'patient' AND deleted_at IS NULL;

CREATE TABLE patient_portal_accounts (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    patient_id uuid NOT NULL,
    user_id uuid NOT NULL,
    must_change_password boolean NOT NULL DEFAULT true,
    temp_password_expires_at timestamptz,
    last_login_at timestamptz,
    is_active boolean NOT NULL DEFAULT true,
    created_by uuid,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, patient_id) REFERENCES patients (company_id, id),
    FOREIGN KEY (company_id, user_id) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    CHECK (NOT must_change_password OR temp_password_expires_at IS NOT NULL)
);
CREATE UNIQUE INDEX patient_portal_accounts_patient_uq ON patient_portal_accounts (patient_id) WHERE deleted_at IS NULL;
CREATE UNIQUE INDEX patient_portal_accounts_user_uq ON patient_portal_accounts (user_id) WHERE deleted_at IS NULL;
CREATE INDEX patient_portal_accounts_created_by_idx ON patient_portal_accounts (created_by) WHERE created_by IS NOT NULL;

-- composite-FK target for report_access_tokens.delivery_id
ALTER TABLE report_deliveries ADD CONSTRAINT report_deliveries_company_id_id_uq UNIQUE (company_id, id);

-- Public QR / share link. The URL carries the token id + a random secret; ONLY sha256(secret) is stored, so a database leak yields no
-- usable links. A verification-only token shows validity (name initials, test names, approval date) and no results; scope 'view' or
-- 'download' additionally requires the PIN and/or the patient's date of birth (checked against patients.dob through the report).
CREATE TABLE report_access_tokens (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    report_id uuid NOT NULL,
    delivery_id uuid,
    token_hash char(64) NOT NULL,
    scopes jsonb NOT NULL DEFAULT '["verify"]'::jsonb CHECK (jsonb_typeof(scopes) = 'array' AND jsonb_array_length(scopes) > 0),
    expires_at timestamptz NOT NULL,
    require_dob boolean NOT NULL DEFAULT false,
    pin_hash varchar(255),
    failed_attempts smallint NOT NULL DEFAULT 0 CHECK (failed_attempts >= 0),
    locked_until timestamptz,
    access_count integer NOT NULL DEFAULT 0 CHECK (access_count >= 0),
    last_accessed_at timestamptz,
    last_ip inet,
    revoked_at timestamptz,
    revoked_by uuid,
    created_by uuid,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, report_id) REFERENCES reports (company_id, id),
    FOREIGN KEY (company_id, delivery_id) REFERENCES report_deliveries (company_id, id),
    FOREIGN KEY (company_id, revoked_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    CHECK ((revoked_at IS NULL) = (revoked_by IS NULL))
);
CREATE UNIQUE INDEX report_access_tokens_hash_uq ON report_access_tokens (token_hash);
CREATE INDEX report_access_tokens_report_idx ON report_access_tokens (company_id, report_id);
CREATE INDEX report_access_tokens_delivery_idx ON report_access_tokens (company_id, delivery_id) WHERE delivery_id IS NOT NULL;
CREATE INDEX report_access_tokens_live_idx ON report_access_tokens (company_id, expires_at) WHERE revoked_at IS NULL;
CREATE INDEX report_access_tokens_revoked_by_idx ON report_access_tokens (revoked_by) WHERE revoked_by IS NOT NULL;
CREATE INDEX report_access_tokens_created_by_idx ON report_access_tokens (created_by) WHERE created_by IS NOT NULL;

-- Delivery tracking reuses notification_logs (no second log table): retries, provider receipts, read receipts.
ALTER TABLE notification_logs
    ADD COLUMN attempts smallint NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    ADD COLUMN next_retry_at timestamptz,
    ADD COLUMN delivered_at timestamptz,
    ADD COLUMN read_at timestamptz,
    ADD COLUMN provider_status varchar(40);
CREATE UNIQUE INDEX notification_logs_provider_ref_uq ON notification_logs (company_id, channel, provider_ref) WHERE provider_ref IS NOT NULL;
-- retry worker: due retries only
CREATE INDEX notification_logs_retry_idx ON notification_logs (next_retry_at) WHERE status IN ('queued','failed') AND next_retry_at IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP INDEX IF EXISTS notification_logs_provider_ref_uq;
ALTER TABLE notification_logs DROP COLUMN IF EXISTS attempts, DROP COLUMN IF EXISTS next_retry_at, DROP COLUMN IF EXISTS delivered_at, DROP COLUMN IF EXISTS read_at, DROP COLUMN IF EXISTS provider_status;
DROP TABLE IF EXISTS report_access_tokens CASCADE;
ALTER TABLE report_deliveries DROP CONSTRAINT IF EXISTS report_deliveries_company_id_id_uq;
DROP TABLE IF EXISTS patient_portal_accounts CASCADE;
ALTER TABLE users DROP CONSTRAINT IF EXISTS users_patient_requires_company_chk, DROP COLUMN IF EXISTS account_type;
SQL);
    }
};
