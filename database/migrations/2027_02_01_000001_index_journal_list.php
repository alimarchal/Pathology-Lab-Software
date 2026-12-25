<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The journal of all branches is listed newest first (entry_date, created_at). Without this index every page sorted every entry of the company. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX IF NOT EXISTS accounting_je_list_idx ON accounting_journal_entries (company_id, entry_date DESC, created_at DESC)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS accounting_je_list_idx');
    }
};
