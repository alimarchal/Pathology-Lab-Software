<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * discounts.type_key/type_name: which of the lab's discount types was given (a snapshot; types live in the setting billing.discount_types).
 * due_followups: what was done about a patient's unpaid balance: a promise to pay on a date, a reminder sent, or a note. Never edited or deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE discounts ADD COLUMN type_key varchar(40), ADD COLUMN type_name varchar(80),
    ADD CONSTRAINT discounts_type_check CHECK ((type_key IS NULL) = (type_name IS NULL));
CREATE INDEX discounts_type_idx ON discounts (company_id, type_key, created_at DESC) WHERE type_key IS NOT NULL;

CREATE TABLE due_followups (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid,
    patient_id uuid NOT NULL,
    kind varchar(10) NOT NULL CHECK (kind IN ('promise','reminder','note')),
    promised_date date,
    note varchar(300),
    created_by uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, patient_id) REFERENCES patients (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    CHECK ((kind = 'promise') = (promised_date IS NOT NULL)),
    CHECK (kind <> 'note' OR length(btrim(coalesce(note, ''))) > 0)
);
CREATE INDEX due_followups_patient_idx ON due_followups (company_id, patient_id, created_at DESC);
CREATE INDEX due_followups_branch_idx ON due_followups (company_id, branch_id) WHERE branch_id IS NOT NULL;
CREATE INDEX due_followups_created_by_idx ON due_followups (company_id, created_by);
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS due_followups;
ALTER TABLE discounts DROP CONSTRAINT IF EXISTS discounts_type_check, DROP COLUMN IF EXISTS type_key, DROP COLUMN IF EXISTS type_name;
SQL);
    }
};
