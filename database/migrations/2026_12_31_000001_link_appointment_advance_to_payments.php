<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Appointment advance = a REAL payment (addendum 24 "Money"): payments.appointment_id marks a deposit taken before any invoice exists (it posts to
// customer advances through the normal payment poster), appointments.advance_payment_id points at it. Composite tenant FKs on both sides.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE payments ADD COLUMN appointment_id uuid;
ALTER TABLE payments ADD CONSTRAINT payments_appointment_fk FOREIGN KEY (company_id, appointment_id) REFERENCES appointments (company_id, id);
CREATE INDEX payments_appointment_idx ON payments (company_id, appointment_id) WHERE appointment_id IS NOT NULL;

ALTER TABLE appointments ADD COLUMN advance_payment_id uuid;
ALTER TABLE appointments ADD CONSTRAINT appointments_advance_payment_fk FOREIGN KEY (company_id, advance_payment_id) REFERENCES payments (company_id, id);
CREATE INDEX appointments_advance_payment_idx ON appointments (company_id, advance_payment_id) WHERE advance_payment_id IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE appointments DROP COLUMN IF EXISTS advance_payment_id;
ALTER TABLE payments DROP COLUMN IF EXISTS appointment_id;
SQL);
    }
};
