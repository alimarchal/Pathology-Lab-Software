<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Sanctum tokens with uuid keys (tokenable = users row, staff or patient portal; the company is the user's). No company_id column on purpose: token lookup happens before any tenant exists.
CREATE TABLE personal_access_tokens (
    id                    uuid PRIMARY KEY,
    tokenable_type        varchar(100) NOT NULL,
    tokenable_id          uuid NOT NULL,
    name                  varchar(120) NOT NULL,
    token                 char(64) NOT NULL,
    abilities             text,
    rate_limit_per_minute smallint CHECK (rate_limit_per_minute IS NULL OR rate_limit_per_minute BETWEEN 1 AND 6000),
    last_used_at          timestamptz,
    expires_at            timestamptz,
    created_at            timestamptz NOT NULL DEFAULT now(),
    updated_at            timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX personal_access_tokens_token_uq ON personal_access_tokens (token);
CREATE INDEX personal_access_tokens_tokenable_idx ON personal_access_tokens (tokenable_type, tokenable_id);
CREATE INDEX personal_access_tokens_expires_idx ON personal_access_tokens (expires_at) WHERE expires_at IS NOT NULL;

-- Direct-to-S3 uploads: a row exists as 'pending' between "init" (presigned URL issued) and "complete" (object verified).
ALTER TABLE attachments
    ADD COLUMN IF NOT EXISTS status            varchar(8) NOT NULL DEFAULT 'ready' CHECK (status IN ('pending','ready')),
    ADD COLUMN IF NOT EXISTS thumbnail_path    varchar(500),
    ADD COLUMN IF NOT EXISTS upload_expires_at timestamptz;
CREATE INDEX IF NOT EXISTS attachments_pending_idx ON attachments (upload_expires_at) WHERE status = 'pending' AND deleted_at IS NULL;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP INDEX IF EXISTS attachments_pending_idx;
ALTER TABLE attachments DROP COLUMN IF EXISTS upload_expires_at, DROP COLUMN IF EXISTS thumbnail_path, DROP COLUMN IF EXISTS status;
DROP TABLE IF EXISTS personal_access_tokens;
SQL);
    }
};
