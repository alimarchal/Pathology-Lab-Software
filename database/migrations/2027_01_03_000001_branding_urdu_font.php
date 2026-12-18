<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Per-report-design Urdu font (null = follow Settings > Urdu font). Value is an App\Support\Fonts\UrduFonts id. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branding_profiles', function (Blueprint $table) {
            $table->string('urdu_font', 20)->nullable()->after('font_family');
        });
    }

    public function down(): void
    {
        Schema::table('branding_profiles', function (Blueprint $table) {
            $table->dropColumn('urdu_font');
        });
    }
};
