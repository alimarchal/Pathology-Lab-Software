<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Security review 2: a cumulative (never reset) count of wrong date-of-birth / PIN proofs per report link; see ReportAccessService::authorise.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('ALTER TABLE report_access_tokens ADD COLUMN IF NOT EXISTS lifetime_failures integer NOT NULL DEFAULT 0 CHECK (lifetime_failures >= 0)');
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE report_access_tokens DROP COLUMN IF EXISTS lifetime_failures');
    }
};
