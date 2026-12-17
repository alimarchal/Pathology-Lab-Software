<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Addendum 18: provenance on every reference range, SI/conventional unit pairs with stored conversion factors, per-company unit system.
// Nothing here is fetched from the internet; the seeder fills it offline. No citation is invented: ranges default to 'unverified' and
// verified_from_primary_source stays false until a human confirms the primary document.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- provenance of a reference range (a LIVE value, edited with the range; results copy ref_low/ref_high/ref_text as their own snapshot)
ALTER TABLE reference_ranges
    ADD COLUMN source_type varchar(40) NOT NULL DEFAULT 'unverified',
    ADD COLUMN citation text,
    ADD COLUMN source_year smallint,
    ADD COLUMN verified_from_primary_source boolean NOT NULL DEFAULT false;
ALTER TABLE reference_ranges ADD CONSTRAINT reference_ranges_source_type_chk CHECK (source_type IN
    ('ifcc','clsi','who','textbook','manufacturer_insert_required','lab_defined','population_study','unverified'));
ALTER TABLE reference_ranges ADD CONSTRAINT reference_ranges_source_year_chk CHECK (source_year IS NULL OR source_year BETWEEN 1900 AND 2100);
-- "verified" means a human checked a named primary source: an unverified range, or one with no citation, can never carry the flag
ALTER TABLE reference_ranges ADD CONSTRAINT reference_ranges_verified_chk CHECK (NOT verified_from_primary_source OR (source_type <> 'unverified' AND citation IS NOT NULL));
CREATE INDEX reference_ranges_source_idx ON reference_ranges (company_id, source_type) WHERE deleted_at IS NULL;

-- which system a unit belongs to ('neutral' = same symbol in both, e.g. U/L, %)
ALTER TABLE units ADD COLUMN unit_system varchar(12) NOT NULL DEFAULT 'neutral';
ALTER TABLE units ADD CONSTRAINT units_unit_system_chk CHECK (unit_system IN ('si','conventional','neutral'));

-- the unit system a company displays results and ranges in (stored values never change; display converts from unit_conversions)
ALTER TABLE companies ADD COLUMN unit_system varchar(12) NOT NULL DEFAULT 'conventional';
ALTER TABLE companies ADD CONSTRAINT companies_unit_system_chk CHECK (unit_system IN ('si','conventional'));

-- per-analyte conversion:  si_value = conventional_value * factor + offset_value   (offset is non-zero only for HbA1c %, IFCC mmol/mol)
-- analyte_code matches test_parameters.code; one row per analyte and conventional unit.
CREATE TABLE unit_conversions (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    analyte_code varchar(30) NOT NULL,
    conventional_unit_id uuid NOT NULL,
    si_unit_id uuid NOT NULL,
    factor numeric(18,8) NOT NULL CHECK (factor > 0),
    offset_value numeric(18,8) NOT NULL DEFAULT 0,
    si_decimals smallint CHECK (si_decimals BETWEEN 0 AND 6),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, conventional_unit_id) REFERENCES units (company_id, id),
    FOREIGN KEY (company_id, si_unit_id) REFERENCES units (company_id, id),
    CHECK (conventional_unit_id <> si_unit_id)
);
CREATE UNIQUE INDEX unit_conversions_analyte_uq ON unit_conversions (company_id, lower(analyte_code), conventional_unit_id) WHERE deleted_at IS NULL;
CREATE INDEX unit_conversions_conv_unit_idx ON unit_conversions (company_id, conventional_unit_id);
CREATE INDEX unit_conversions_si_unit_idx ON unit_conversions (company_id, si_unit_id);
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS unit_conversions;
ALTER TABLE companies DROP CONSTRAINT IF EXISTS companies_unit_system_chk, DROP COLUMN IF EXISTS unit_system;
ALTER TABLE units DROP CONSTRAINT IF EXISTS units_unit_system_chk, DROP COLUMN IF EXISTS unit_system;
DROP INDEX IF EXISTS reference_ranges_source_idx;
ALTER TABLE reference_ranges DROP CONSTRAINT IF EXISTS reference_ranges_verified_chk, DROP CONSTRAINT IF EXISTS reference_ranges_source_year_chk, DROP CONSTRAINT IF EXISTS reference_ranges_source_type_chk;
ALTER TABLE reference_ranges DROP COLUMN IF EXISTS verified_from_primary_source, DROP COLUMN IF EXISTS source_year, DROP COLUMN IF EXISTS citation, DROP COLUMN IF EXISTS source_type;
SQL);
    }
};
