<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw PostgreSQL DDL. Each migration is one transaction.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Printed-report lifecycle. report_no = "{branch code}-{order no}" (+ "-R{n}" for the n-th amendment): unique per company, human readable,
-- printed on the page and on the public verification page (never the patient or order uuid).
-- released_* = the report may leave the lab (print / e-mail / WhatsApp / portal download). It is stamped automatically when the order is
-- paid, or by a user with reports.release_unpaid who must give a reason (released_unpaid + release_note).
ALTER TABLE reports
    ADD COLUMN report_no varchar(60),
    ADD COLUMN amendment_reason varchar(500),
    ADD COLUMN page_count smallint CHECK (page_count IS NULL OR page_count > 0),
    ADD COLUMN verify_token_id uuid,
    ADD COLUMN released_at timestamptz,
    ADD COLUMN released_by uuid,
    ADD COLUMN released_unpaid boolean NOT NULL DEFAULT false,
    ADD COLUMN release_note varchar(500),
    ADD CONSTRAINT reports_released_by_user_fk FOREIGN KEY (company_id, released_by) REFERENCES users (company_id, id),
    ADD CONSTRAINT reports_verify_token_fk FOREIGN KEY (company_id, verify_token_id) REFERENCES report_access_tokens (company_id, id),
    ADD CONSTRAINT reports_unpaid_release_chk CHECK (NOT released_unpaid OR (released_at IS NOT NULL AND length(btrim(coalesce(release_note, ''))) >= 5)),
    ADD CONSTRAINT reports_amendment_reason_chk CHECK (version = 1 OR amendment_reason IS NULL OR length(btrim(amendment_reason)) > 0);
CREATE UNIQUE INDEX reports_report_no_uq ON reports (company_id, report_no) WHERE report_no IS NOT NULL;
CREATE INDEX reports_verify_token_idx ON reports (company_id, verify_token_id) WHERE verify_token_id IS NOT NULL;
CREATE INDEX reports_released_by_idx ON reports (released_by) WHERE released_by IS NOT NULL;
-- "ready but held" queue (finalised, not yet released because unpaid)
CREATE INDEX reports_held_idx ON reports (company_id, signed_at) WHERE status = 'final' AND released_at IS NULL;

-- Delivery bookkeeping. The real recipient (phone / e-mail) is PHI: it is kept encrypted (recipient_encrypted, Laravel `encrypted` cast) and
-- `recipient` only holds a masked form for lists and logs. mode: attachment (PDF attached) | link (secure link) | wa_link (click-to-send).
ALTER TABLE report_deliveries
    ADD COLUMN mode varchar(10) NOT NULL DEFAULT 'link' CHECK (mode IN ('attachment','link','wa_link')),
    ADD COLUMN recipient_encrypted text,
    ADD COLUMN provider_ref varchar(120),
    ADD COLUMN last_attempt_at timestamptz,
    ADD COLUMN next_retry_at timestamptz;
CREATE INDEX report_deliveries_retry_idx ON report_deliveries (next_retry_at) WHERE status IN ('queued','failed') AND next_retry_at IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP INDEX IF EXISTS report_deliveries_retry_idx;
ALTER TABLE report_deliveries DROP COLUMN IF EXISTS mode, DROP COLUMN IF EXISTS recipient_encrypted, DROP COLUMN IF EXISTS provider_ref,
    DROP COLUMN IF EXISTS last_attempt_at, DROP COLUMN IF EXISTS next_retry_at;
DROP INDEX IF EXISTS reports_held_idx;
DROP INDEX IF EXISTS reports_released_by_idx;
DROP INDEX IF EXISTS reports_verify_token_idx;
DROP INDEX IF EXISTS reports_report_no_uq;
ALTER TABLE reports
    DROP CONSTRAINT IF EXISTS reports_amendment_reason_chk, DROP CONSTRAINT IF EXISTS reports_unpaid_release_chk,
    DROP CONSTRAINT IF EXISTS reports_verify_token_fk, DROP CONSTRAINT IF EXISTS reports_released_by_user_fk,
    DROP COLUMN IF EXISTS report_no, DROP COLUMN IF EXISTS amendment_reason, DROP COLUMN IF EXISTS page_count, DROP COLUMN IF EXISTS verify_token_id,
    DROP COLUMN IF EXISTS released_at, DROP COLUMN IF EXISTS released_by, DROP COLUMN IF EXISTS released_unpaid, DROP COLUMN IF EXISTS release_note;
SQL);
    }
};
