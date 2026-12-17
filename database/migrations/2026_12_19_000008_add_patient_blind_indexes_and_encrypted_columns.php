<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw PostgreSQL DDL. Each migration is one transaction.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Patient PII is stored with the Laravel `encrypted` cast (random IV: ciphertext is NOT searchable and far longer than the plain value),
-- so the columns widen to text and exact-match lookups use a keyed blind index: *_bidx = HMAC-SHA256(key, company|field|normalised value).
-- Only equality is possible (phone/CNIC/e-mail exact match); partial / prefix search on these fields is intentionally gone.
-- Not unique on purpose: families share a phone, children share a guardian's CNIC. mrn stays plain and unique (printed on every sheet).
DROP INDEX IF EXISTS patients_phone_idx;
DROP INDEX IF EXISTS patients_cnic_idx;
ALTER TABLE patients
    ALTER COLUMN cnic TYPE text,
    ALTER COLUMN phone TYPE text,
    ALTER COLUMN email TYPE text,
    ALTER COLUMN address TYPE text,
    ALTER COLUMN guardian_name TYPE text,
    ADD COLUMN cnic_bidx char(64),
    ADD COLUMN phone_bidx char(64),
    ADD COLUMN email_bidx char(64);
CREATE INDEX patients_cnic_bidx_idx ON patients (company_id, cnic_bidx) WHERE cnic_bidx IS NOT NULL AND deleted_at IS NULL;
CREATE INDEX patients_phone_bidx_idx ON patients (company_id, phone_bidx) WHERE phone_bidx IS NOT NULL AND deleted_at IS NULL;
CREATE INDEX patients_email_bidx_idx ON patients (company_id, email_bidx) WHERE email_bidx IS NOT NULL AND deleted_at IS NULL;

-- Rendered PDFs live on the private "phi" disk, encrypted at rest by the application (App\Support\Storage\EncryptedStorage).
ALTER TABLE reports ADD COLUMN pdf_encrypted boolean NOT NULL DEFAULT false;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE reports DROP COLUMN IF EXISTS pdf_encrypted;
DROP INDEX IF EXISTS patients_cnic_bidx_idx;
DROP INDEX IF EXISTS patients_phone_bidx_idx;
DROP INDEX IF EXISTS patients_email_bidx_idx;
ALTER TABLE patients DROP COLUMN IF EXISTS cnic_bidx, DROP COLUMN IF EXISTS phone_bidx, DROP COLUMN IF EXISTS email_bidx;
-- column widths are left as text on purpose (narrowing would fail on ciphertext)
CREATE INDEX patients_phone_idx ON patients (company_id, phone) WHERE deleted_at IS NULL;
CREATE INDEX patients_cnic_idx ON patients (company_id, cnic) WHERE cnic IS NOT NULL AND deleted_at IS NULL;
SQL);
    }
};
