<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The ready-made report template (letterhead + footer) of a design profile; see App\Services\Reports\ReportDesigns. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE branding_profiles ADD COLUMN design varchar(20) NOT NULL DEFAULT 'standard' CHECK (design ~ '^[a-z]+$')");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE branding_profiles DROP COLUMN IF EXISTS design');
    }
};
