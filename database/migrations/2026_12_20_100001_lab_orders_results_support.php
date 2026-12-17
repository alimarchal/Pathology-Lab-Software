<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw PostgreSQL DDL (composite tenant FKs, CHECKs, partial indexes). Each migration is one transaction.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- 'sample_collected' is 16 characters: the original varchar(15) status columns could never store it (first order with a collected tube failed).
ALTER TABLE orders ALTER COLUMN status TYPE varchar(20);
ALTER TABLE order_items ALTER COLUMN status TYPE varchar(20);

-- Analyzer HMAC credentials: api_key_id is public (sent in a header), api_secret is stored with the Laravel `encrypted` cast.
ALTER TABLE instruments
    ADD COLUMN api_key_id varchar(40),
    ADD COLUMN api_secret text,
    ADD COLUMN last_message_at timestamptz,
    ADD CONSTRAINT instruments_api_pair_chk CHECK ((api_key_id IS NULL) = (api_secret IS NULL));
CREATE UNIQUE INDEX instruments_api_key_uq ON instruments (api_key_id) WHERE api_key_id IS NOT NULL;

-- A result released without a human verifier (auto-verification rules) is marked so the printed report / audit can say so.
ALTER TABLE results ADD COLUMN auto_verified boolean NOT NULL DEFAULT false;

-- Duplicate patient merge: the merged row stays (history, FKs) but points at the surviving record and is soft-deleted.
ALTER TABLE patients
    ADD COLUMN merged_into_id uuid,
    ADD COLUMN merged_at timestamptz,
    ADD COLUMN merged_by uuid,
    ADD CONSTRAINT patients_merged_into_fk FOREIGN KEY (company_id, merged_into_id) REFERENCES patients (company_id, id),
    ADD CONSTRAINT patients_merged_by_user_fk FOREIGN KEY (company_id, merged_by) REFERENCES users (company_id, id),
    ADD CONSTRAINT patients_merge_chk CHECK ((merged_into_id IS NULL) = (merged_at IS NULL) AND (merged_into_id IS NULL OR merged_into_id <> id));
CREATE INDEX patients_merged_into_idx ON patients (company_id, merged_into_id) WHERE merged_into_id IS NOT NULL;

-- Four-eyes requests: a cashier asks, someone with the approving permission decides. The decision runs the action
-- (discount / waiver / refund) with requested_by as creator and decided_by as approver; the DB also forbids creator = approver on refunds.
CREATE TABLE approval_requests (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    kind varchar(10) NOT NULL CHECK (kind IN ('discount','waiver','refund')),
    status varchar(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','cancelled')),
    subject_type varchar(10) NOT NULL CHECK (subject_type IN ('invoice','payment')),
    subject_id uuid NOT NULL,
    payload jsonb NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(payload) = 'object'),
    reason varchar(500) NOT NULL CHECK (length(btrim(reason)) > 0),
    requested_by uuid NOT NULL,
    decided_by uuid,
    decided_at timestamptz,
    decision_note varchar(500),
    result_id uuid,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, requested_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, decided_by) REFERENCES users (company_id, id),
    CHECK ((status = 'pending') = (decided_at IS NULL)),
    CHECK (status = 'cancelled' OR (decided_by IS NULL) = (decided_at IS NULL)),
    CHECK (status NOT IN ('approved','rejected') OR decided_by IS NOT NULL AND decided_by <> requested_by)
);
CREATE INDEX approval_requests_pending_idx ON approval_requests (company_id, branch_id, kind, created_at) WHERE status = 'pending';
CREATE INDEX approval_requests_subject_idx ON approval_requests (company_id, subject_type, subject_id);
CREATE INDEX approval_requests_requested_by_idx ON approval_requests (company_id, requested_by, created_at DESC);
CREATE INDEX approval_requests_decided_by_idx ON approval_requests (decided_by) WHERE decided_by IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS approval_requests CASCADE;
ALTER TABLE patients DROP CONSTRAINT IF EXISTS patients_merge_chk, DROP CONSTRAINT IF EXISTS patients_merged_by_user_fk, DROP CONSTRAINT IF EXISTS patients_merged_into_fk,
    DROP COLUMN IF EXISTS merged_into_id, DROP COLUMN IF EXISTS merged_at, DROP COLUMN IF EXISTS merged_by;
ALTER TABLE results DROP COLUMN IF EXISTS auto_verified;
DROP INDEX IF EXISTS instruments_api_key_uq;
ALTER TABLE instruments DROP CONSTRAINT IF EXISTS instruments_api_pair_chk, DROP COLUMN IF EXISTS api_key_id, DROP COLUMN IF EXISTS api_secret, DROP COLUMN IF EXISTS last_message_at;
SQL);
    }
};
