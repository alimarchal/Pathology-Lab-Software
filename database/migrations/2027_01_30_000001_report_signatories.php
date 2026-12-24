<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lab-chosen signature places on a report. printed = false keeps the approver on record (and named in the line under the signatures) when the
 * lab prints other names; role 'signatory' = printed because the lab chose the person, who approved nothing on this report.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE report_signers
    ADD COLUMN printed boolean NOT NULL DEFAULT true,
    DROP CONSTRAINT report_signers_role_check,
    ADD CONSTRAINT report_signers_role_check CHECK (role IN ('reporter','verifier','approver','co_signer','signatory')),
    ADD CONSTRAINT report_signers_signatory_check CHECK (role <> 'signatory' OR (printed AND NOT stamped));
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE report_signers DROP CONSTRAINT IF EXISTS report_signers_signatory_check, DROP COLUMN IF EXISTS printed;
SQL);
    }
};
