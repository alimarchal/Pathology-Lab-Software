<?php

use App\Services\Analyzer\MachineSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Curated machine library (analyzers common in Pakistani labs): reference data shared by every company, read-only through the API, seeded by
// `analyzer:seed-library`. No company_id on purpose: it holds no lab data. What a lab creates from it (instrument, profile, maps) is tenant-scoped.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE analyzer_machine_models (
    id uuid PRIMARY KEY,
    key varchar(100) NOT NULL UNIQUE,
    vendor varchar(80) NOT NULL,
    model varchar(120) NOT NULL,
    aliases varchar(255) NOT NULL DEFAULT '',
    category varchar(20) NOT NULL CHECK (category IN ('hematology','chemistry','immunoassay','electrolyte','coagulation','urine','hba1c','blood_gas','esr','microbiology','molecular','elisa','imaging','generic')),
    family varchar(20) NOT NULL CHECK (family IN ('haematology_3part','haematology_5part','biochemistry','immunoassay','electrolyte','urine_strip','urine_sediment','coagulation','blood_gas','ecg','ultrasound','microscope','other')),
    interface_type varchar(8) NOT NULL CHECK (interface_type IN ('hl7','astm','file')),
    transport varchar(10) NOT NULL CHECK (transport IN ('tcp','serial','file','db')),
    direction varchar(3) NOT NULL DEFAULT 'uni' CHECK (direction IN ('uni','bi')),
    baud integer CHECK (baud IS NULL OR baud BETWEEN 300 AND 115200),
    serial_format varchar(8),
    code_style varchar(14) NOT NULL DEFAULT 'mnemonic' CHECK (code_style IN ('mnemonic','loinc','lab_defined','csv_header','image_file')),
    code_map jsonb NOT NULL DEFAULT '[]',
    images jsonb NOT NULL DEFAULT '[]',
    image_support varchar(10) NOT NULL DEFAULT 'none' CHECK (image_support IN ('none','hl7_ed','file_drop')),
    has_results boolean NOT NULL DEFAULT true,
    setup_extra jsonb NOT NULL DEFAULT '[]',
    notes text,
    units_note text,
    links jsonb NOT NULL DEFAULT '[]',
    popularity smallint NOT NULL DEFAULT 2 CHECK (popularity BETWEEN 1 AND 3),
    verify_note varchar(300) NOT NULL DEFAULT 'Verify against your analyzer''s interface manual: this is a template from general knowledge, not a certified driver.',
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX analyzer_machine_models_cat_idx ON analyzer_machine_models (category, vendor, model);
SQL);
        app(MachineSeeder::class)->seed(); // every migrated database has the library; `analyzer:seed-library` refreshes it
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS analyzer_machine_models');
    }
};
