<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Language of the AI block on ONE report (both|ur|en); null = the lab's setting `reports.ai_language`. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE ai_analyses ADD COLUMN print_language varchar(4) CHECK (print_language IN ('both','ur','en'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE ai_analyses DROP COLUMN IF EXISTS print_language');
    }
};
