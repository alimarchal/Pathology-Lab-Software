<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw PostgreSQL DDL. Digital signature stamp: per-signer opt-in with recorded consent; a frozen per-report record of whether a stamp was applied.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- The signer's own switch + consent. Auto-sign needs an image and a recorded consent given BY THE SIGNER HIMSELF (consent_user_id = user_id).
ALTER TABLE user_signatures
    ADD COLUMN signature_source varchar(10) CHECK (signature_source IN ('upload','drawn')),
    ADD COLUMN auto_sign_enabled boolean NOT NULL DEFAULT false,
    ADD COLUMN consent_user_id uuid,
    ADD COLUMN consent_at timestamptz,
    ADD COLUMN consent_version smallint,
    ADD CONSTRAINT user_signatures_auto_sign_check CHECK (
        NOT auto_sign_enabled OR (signature_path IS NOT NULL AND consent_at IS NOT NULL AND consent_user_id = user_id)
    );

-- Frozen at approval: was the signature image stamped for THIS report, and the short verification reference printed with it.
-- stamped = false -> the block prints name / qualification / registration and a blank line for a wet signature (no image is copied).
ALTER TABLE report_signers
    ADD COLUMN stamped boolean NOT NULL DEFAULT false,
    ADD COLUMN stamp_ref varchar(16),
    ADD COLUMN signature_sha256 char(64),
    ADD COLUMN consent_at timestamptz,
    ADD CONSTRAINT report_signers_stamp_check CHECK (NOT stamped OR (signature_path IS NOT NULL AND stamp_ref IS NOT NULL AND consent_at IS NOT NULL));
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE report_signers DROP CONSTRAINT IF EXISTS report_signers_stamp_check, DROP COLUMN IF EXISTS stamped, DROP COLUMN IF EXISTS stamp_ref, DROP COLUMN IF EXISTS signature_sha256, DROP COLUMN IF EXISTS consent_at;
ALTER TABLE user_signatures DROP CONSTRAINT IF EXISTS user_signatures_auto_sign_check, DROP COLUMN IF EXISTS signature_source, DROP COLUMN IF EXISTS auto_sign_enabled, DROP COLUMN IF EXISTS consent_user_id, DROP COLUMN IF EXISTS consent_at, DROP COLUMN IF EXISTS consent_version;
SQL);
    }
};
