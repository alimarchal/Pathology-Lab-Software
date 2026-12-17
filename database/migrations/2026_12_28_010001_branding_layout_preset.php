<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Layout preset of the printed report (Classic / Modern / Compact). Logo, header, footer, colours stay per profile and work with every preset.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE branding_profiles
    ADD COLUMN layout_preset varchar(10) NOT NULL DEFAULT 'classic' CHECK (layout_preset IN ('classic','modern','compact'));
SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE branding_profiles DROP COLUMN layout_preset');
    }
};
