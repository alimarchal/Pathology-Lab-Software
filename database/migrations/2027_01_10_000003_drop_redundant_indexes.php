<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Redundant indexes found by the catalogue audit (same table, same predicate, same leading columns and opclasses; a longer or UNIQUE index already serves every
 * query the shorter one could). Each one costs a write on every INSERT/UPDATE of its table for no read benefit.
 *
 *   accounting_je_source_idx     (company_id, source_type, source_id) WHERE source_type IS NOT NULL
 *                                 is a prefix of accounting_je_source_uq (company_id, source_type, source_id, source_event) with the same predicate.
 *   whatsapp_settings_phone_idx  (phone_number_id) WHERE phone_number_id IS NOT NULL
 *                                 is the same definition as the unique whatsapp_settings_phone_uniq added by 2027_01_01_000001.
 *
 * Neither index backs a constraint or a foreign key (verified: pg_constraint.conindid, lab_fk_gaps() is still empty afterwards).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
DROP INDEX IF EXISTS accounting_je_source_idx;
DROP INDEX IF EXISTS whatsapp_settings_phone_idx;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
CREATE INDEX IF NOT EXISTS accounting_je_source_idx ON accounting_journal_entries (company_id, source_type, source_id) WHERE source_type IS NOT NULL;
CREATE INDEX IF NOT EXISTS whatsapp_settings_phone_idx ON whatsapp_settings (phone_number_id) WHERE phone_number_id IS NOT NULL;
SQL);
    }
};
