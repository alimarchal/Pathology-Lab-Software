<?php

use App\Support\Lab\RepeatWindows;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Addendum 26: per-test repeat window. NULL or 0 = no warning for this test; otherwise a re-order within that many days is flagged (warn, never block).
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE tests ADD COLUMN repeat_warning_days smallint CHECK (repeat_warning_days IS NULL OR repeat_warning_days BETWEEN 0 AND 3650);
SQL);

        RepeatWindows::applyDefaults();
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE tests DROP COLUMN IF EXISTS repeat_warning_days;');
    }
};
