<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Addendum 19: printed credentials (the temporary password stays readable, encrypted by the app, only while unused and unexpired so a reprint shows
// the same one), a second check at first sign-in (date of birth or last 4 phone digits) with its own lockout, and ONE active session per patient account.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE patient_portal_accounts
    ADD COLUMN temp_password_enc text,
    ADD COLUMN second_check_failures smallint NOT NULL DEFAULT 0 CHECK (second_check_failures >= 0),
    ADD COLUMN locked_until timestamptz,
    ADD COLUMN session_hash char(64),
    ADD COLUMN session_started_at timestamptz,
    ADD COLUMN session_seen_at timestamptz,
    ADD CONSTRAINT patient_portal_accounts_temp_enc_chk CHECK (temp_password_enc IS NULL OR must_change_password),
    ADD CONSTRAINT patient_portal_accounts_session_chk CHECK ((session_hash IS NULL) = (session_seen_at IS NULL));

-- any password that was issued before this release is unknown (it was never stored): those accounts simply print no password
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE patient_portal_accounts
    DROP CONSTRAINT IF EXISTS patient_portal_accounts_temp_enc_chk,
    DROP CONSTRAINT IF EXISTS patient_portal_accounts_session_chk,
    DROP COLUMN IF EXISTS temp_password_enc, DROP COLUMN IF EXISTS second_check_failures, DROP COLUMN IF EXISTS locked_until,
    DROP COLUMN IF EXISTS session_hash, DROP COLUMN IF EXISTS session_started_at, DROP COLUMN IF EXISTS session_seen_at;
SQL);
    }
};
