<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw PostgreSQL DDL: composite (company_id,id) FKs, CHECKs and partial indexes are not expressible in Blueprint.
// Laravel wraps each migration in a transaction on PostgreSQL, so every file is all-or-nothing.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Extensions used for fuzzy search (pg_trgm) and range-overlap exclusion (btree_gist).
-- Both are "trusted" extensions on PG13+, so the database owner may create them; skipped quietly if unavailable.
DO $$
BEGIN
    CREATE EXTENSION IF NOT EXISTS pg_trgm;
    CREATE EXTENSION IF NOT EXISTS btree_gist;
EXCEPTION WHEN OTHERS THEN
    RAISE NOTICE 'pg_trgm / btree_gist not installed: %', SQLERRM;
END $$;

-- Gapless document numbers: the service does SELECT ... FOR UPDATE on one row, uses next_value, increments.
-- year = 0 means "never resets"; branch_id NULL means company-wide (e.g. patient MRN).
CREATE TABLE number_sequences (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id  bigint      NOT NULL REFERENCES companies (id),
    branch_id   bigint,
    type        varchar(30) NOT NULL,
    year        smallint    NOT NULL DEFAULT 0,
    prefix      varchar(20) NOT NULL DEFAULT '',
    padding     smallint    NOT NULL DEFAULT 6,
    next_value  bigint      NOT NULL DEFAULT 1,
    created_at  timestamptz NOT NULL DEFAULT now(),
    updated_at  timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    CHECK (next_value >= 1), CHECK (padding BETWEEN 0 AND 12), CHECK (year BETWEEN 0 AND 2999)
);
CREATE UNIQUE INDEX number_sequences_scope_uq ON number_sequences (company_id, COALESCE(branch_id, 0), type, year);
CREATE INDEX number_sequences_branch_idx ON number_sequences (company_id, branch_id);

-- Append-only audit trail. RANGE-partitioned by month/year on created_at (PK must contain the partition key).
-- Nothing references this table, so partitions can be detached/archived freely.
-- Ops: create next year's partition before 1 January (scheduled command); rows outside any range land in audit_logs_default.
-- user_id is a composite FK (company_id, user_id) -> users (company_id, id) so an actor can never belong to another company;
-- users are only ever soft-deleted, so the log still outlives them. Platform admins (company_id NULL) acting inside a tenant are
-- recorded in platform_user_id instead (plain FK), because they cannot satisfy the composite key.
-- IMMUTABLE: a BEFORE UPDATE OR DELETE trigger rejects row changes. Partition maintenance (DETACH/DROP PARTITION, CREATE
-- PARTITION) is DDL and does not fire row triggers, so retention and archiving still work; TRUNCATE is likewise DDL-level (revoke it from the app role).
CREATE TABLE audit_logs (
    id              bigint GENERATED ALWAYS AS IDENTITY,
    created_at      timestamptz  NOT NULL DEFAULT now(),
    company_id      bigint       NOT NULL REFERENCES companies (id),
    branch_id       bigint,
    user_id         bigint,
    platform_user_id bigint REFERENCES users (id),
    event           varchar(30)  NOT NULL,
    auditable_type  varchar(100) NOT NULL,
    auditable_id    bigint       NOT NULL,
    old_values      jsonb,
    new_values      jsonb,
    ip_address      inet,
    user_agent      varchar(255),
    request_id      varchar(40),
    PRIMARY KEY (id, created_at),
    CHECK (event IN ('created','updated','deleted','restored','voided','login','logout','viewed','exported','custom',
                      'login_failed','lockout','branch_switch','acting_company','role_assigned','role_revoked','permission_assigned','permission_revoked'))
) PARTITION BY RANGE (created_at);
CREATE TABLE audit_logs_default PARTITION OF audit_logs DEFAULT;
DO $$
DECLARE y int;
BEGIN
    FOR y IN 2026..2029 LOOP
        EXECUTE format('CREATE TABLE audit_logs_%s PARTITION OF audit_logs FOR VALUES FROM (%L) TO (%L)',
                       y, y || '-01-01 00:00:00+00', (y + 1) || '-01-01 00:00:00+00');
    END LOOP;
END $$;
CREATE INDEX audit_logs_entity_idx ON audit_logs (company_id, auditable_type, auditable_id, created_at DESC);
CREATE INDEX audit_logs_user_idx   ON audit_logs (company_id, user_id, created_at DESC) WHERE user_id IS NOT NULL;
CREATE INDEX audit_logs_time_idx   ON audit_logs (company_id, created_at DESC);

CREATE OR REPLACE FUNCTION audit_logs_immutable() RETURNS trigger LANGUAGE plpgsql AS $fn$
BEGIN
    RAISE EXCEPTION 'audit_logs is append-only (% blocked)', TG_OP USING ERRCODE = 'restrict_violation';
END
$fn$;
-- A trigger on the partitioned parent is cloned to every partition (existing and future), PG13+.
CREATE TRIGGER audit_logs_no_change BEFORE UPDATE OR DELETE ON audit_logs
    FOR EACH ROW EXECUTE FUNCTION audit_logs_immutable();

CREATE TABLE notification_logs (
    id              bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id      bigint       NOT NULL REFERENCES companies (id),
    branch_id       bigint,
    channel         varchar(15)  NOT NULL CHECK (channel IN ('sms','email','whatsapp','push')),
    recipient       varchar(190) NOT NULL,
    template        varchar(80),
    subject         varchar(255),
    body            varchar(500), -- PHI: only a short excerpt is kept; the full message lives at the provider/template
    status          varchar(15)  NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','sent','delivered','failed')),
    provider_ref    varchar(120),
    error           text,
    notifiable_type varchar(100),
    notifiable_id   bigint,
    sent_at         timestamptz,
    created_at      timestamptz  NOT NULL DEFAULT now(),
    updated_at      timestamptz  NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    UNIQUE (company_id, id)
);
CREATE INDEX notification_logs_notifiable_idx ON notification_logs (company_id, notifiable_type, notifiable_id);
CREATE INDEX notification_logs_branch_idx ON notification_logs (company_id, branch_id);
-- retry worker only scans unfinished rows
CREATE INDEX notification_logs_pending_idx ON notification_logs (company_id, created_at) WHERE status IN ('queued','failed');

-- Polymorphic (attachable_type, attachable_id): cannot carry an FK, integrity is enforced by the service layer.
CREATE TABLE attachments (
    id              bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id      bigint       NOT NULL REFERENCES companies (id),
    branch_id       bigint,
    attachable_type varchar(100) NOT NULL,
    attachable_id   bigint       NOT NULL,
    collection      varchar(50)  NOT NULL DEFAULT 'default',
    disk            varchar(30)  NOT NULL DEFAULT 'local',
    path            varchar(500) NOT NULL,
    original_name   varchar(255) NOT NULL,
    mime_type       varchar(120) NOT NULL,
    size_bytes      bigint       NOT NULL CHECK (size_bytes >= 0),
    checksum_sha256 char(64),
    uploaded_by     bigint,
    created_at      timestamptz  NOT NULL DEFAULT now(),
    updated_at      timestamptz  NOT NULL DEFAULT now(),
    deleted_at      timestamptz,
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    UNIQUE (company_id, id)
);
CREATE INDEX attachments_attachable_idx ON attachments (company_id, attachable_type, attachable_id) WHERE deleted_at IS NULL;
CREATE INDEX attachments_branch_idx ON attachments (company_id, branch_id);
CREATE INDEX attachments_uploader_idx ON attachments (uploaded_by);
-- Actor columns must belong to the same company as the row (MATCH SIMPLE: NULL actor = no check).
ALTER TABLE attachments ADD CONSTRAINT attachments_uploaded_by_user_fk FOREIGN KEY (company_id, uploaded_by) REFERENCES users (company_id, id);
ALTER TABLE audit_logs ADD CONSTRAINT audit_logs_user_id_user_fk FOREIGN KEY (company_id, user_id) REFERENCES users (company_id, id);
SQL);
    }

    public function down(): void
    {
        foreach (['attachments', 'notification_logs', 'audit_logs', 'number_sequences'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table} CASCADE");
        }
        DB::statement('DROP FUNCTION IF EXISTS audit_logs_immutable()');
    }
};
