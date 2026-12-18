<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Operations tables.
//   backups / system_state   instance-wide (a backup holds EVERY company; there is no company_id): the run log of lab:backup and the installed version.
//   import_runs / import_external_ids / legacy_reports   per company: data migration from an old system (dry-run previews are never stored).
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE backups (
    id uuid PRIMARY KEY,
    status varchar(10) NOT NULL DEFAULT 'running' CHECK (status IN ('running','succeeded','failed','pruned')),
    trigger_source varchar(10) NOT NULL DEFAULT 'cli' CHECK (trigger_source IN ('cli','schedule','ui','upgrade')),
    started_at timestamptz NOT NULL DEFAULT now(),
    finished_at timestamptz,
    disk varchar(40) NOT NULL,
    path varchar(500),
    manifest_path varchar(500),
    size_bytes bigint CHECK (size_bytes IS NULL OR size_bytes >= 0),
    sha256 char(64),
    encrypted boolean NOT NULL DEFAULT true,
    app_version varchar(40),
    pg_server_version varchar(40),
    db_name varchar(120),
    row_counts jsonb,
    error text,
    verified_at timestamptz,
    verify_result jsonb,
    created_by uuid, -- who clicked; deliberately no foreign key: this table is instance-wide (no company_id), so a plain FK to users would break the tenant FK rule
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX backups_started_idx ON backups (started_at DESC);
CREATE INDEX backups_status_idx ON backups (status, started_at DESC);

CREATE TABLE system_state (
    key varchar(100) PRIMARY KEY,
    value jsonb NOT NULL DEFAULT 'null'::jsonb,
    updated_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE import_runs (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    kind varchar(20) NOT NULL CHECK (kind IN ('patients','referrers','opening_balances','legacy_reports')),
    file_name varchar(255) NOT NULL,
    file_sha256 char(64) NOT NULL,
    status varchar(12) NOT NULL CHECK (status IN ('committed','failed')),
    totals jsonb NOT NULL DEFAULT '{}'::jsonb,
    errors jsonb NOT NULL DEFAULT '[]'::jsonb,
    created_by uuid,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id)
);
CREATE INDEX import_runs_company_idx ON import_runs (company_id, created_at DESC);
CREATE INDEX import_runs_user_idx ON import_runs (company_id, created_by);

-- Idempotency key of every imported row: the old system's own id (old MRN, doctor code) or, when the file has none, a hash of the row.
-- Importing the same file twice therefore finds its earlier rows and creates nothing new.
CREATE TABLE import_external_ids (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    entity varchar(20) NOT NULL CHECK (entity IN ('patient','referrer','legacy_report','opening_balance')),
    external_id varchar(190) NOT NULL,
    entity_id uuid NOT NULL,
    import_run_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, entity, external_id),
    FOREIGN KEY (company_id, import_run_id) REFERENCES import_runs (company_id, id)
);
CREATE INDEX import_external_ids_entity_idx ON import_external_ids (company_id, entity, entity_id);
CREATE INDEX import_external_ids_run_idx ON import_external_ids (company_id, import_run_id);

-- Historical reports from the old system: a PDF/image attached to a patient with its date, title and source lab. Read-only; NOT structured results.
CREATE TABLE legacy_reports (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    patient_id uuid NOT NULL,
    attachment_id uuid NOT NULL,
    title varchar(200) NOT NULL,
    source_lab varchar(200),
    report_date date NOT NULL,
    created_by uuid,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, patient_id) REFERENCES patients (company_id, id),
    FOREIGN KEY (company_id, attachment_id) REFERENCES attachments (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id)
);
CREATE INDEX legacy_reports_patient_idx ON legacy_reports (company_id, patient_id, report_date DESC);
CREATE INDEX legacy_reports_attachment_idx ON legacy_reports (company_id, attachment_id);
CREATE INDEX legacy_reports_user_idx ON legacy_reports (company_id, created_by);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS legacy_reports, import_external_ids, import_runs, system_state, backups;');
    }
};
