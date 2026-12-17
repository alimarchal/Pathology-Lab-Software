<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// A verified_from_primary_source stamp must never cover changed numbers: editing bounds, band, critical limits, text, method or dates of a
// verified range, or changing its parameter's unit, resets verified to false and the range goes back to needs_review.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION reference_ranges_reset_verified() RETURNS trigger AS $$
BEGIN
    IF OLD.verified_from_primary_source AND (
        NEW.sex IS DISTINCT FROM OLD.sex OR NEW.age_min_days IS DISTINCT FROM OLD.age_min_days OR NEW.age_max_days IS DISTINCT FROM OLD.age_max_days
        OR NEW.low IS DISTINCT FROM OLD.low OR NEW.high IS DISTINCT FROM OLD.high
        OR NEW.critical_low IS DISTINCT FROM OLD.critical_low OR NEW.critical_high IS DISTINCT FROM OLD.critical_high
        OR NEW.text_range IS DISTINCT FROM OLD.text_range OR NEW.method_id IS DISTINCT FROM OLD.method_id
        OR NEW.effective_from IS DISTINCT FROM OLD.effective_from OR NEW.effective_to IS DISTINCT FROM OLD.effective_to) THEN
        NEW.verified_from_primary_source := false;
        NEW.condition := 'needs_review';
        NEW.reviewed_by := NULL;
        NEW.reviewed_at := NULL;
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER reference_ranges_reset_verified BEFORE UPDATE ON reference_ranges FOR EACH ROW EXECUTE FUNCTION reference_ranges_reset_verified();

CREATE OR REPLACE FUNCTION test_parameters_reset_verified_ranges() RETURNS trigger AS $$
BEGIN
    UPDATE reference_ranges SET verified_from_primary_source = false, condition = 'needs_review', reviewed_by = NULL, reviewed_at = NULL, updated_at = now()
    WHERE parameter_id = NEW.id AND verified_from_primary_source;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER test_parameters_reset_verified_ranges AFTER UPDATE OF unit_id ON test_parameters FOR EACH ROW
    WHEN (OLD.unit_id IS DISTINCT FROM NEW.unit_id) EXECUTE FUNCTION test_parameters_reset_verified_ranges();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS test_parameters_reset_verified_ranges ON test_parameters;
DROP FUNCTION IF EXISTS test_parameters_reset_verified_ranges();
DROP TRIGGER IF EXISTS reference_ranges_reset_verified ON reference_ranges;
DROP FUNCTION IF EXISTS reference_ranges_reset_verified();
SQL);
    }
};
