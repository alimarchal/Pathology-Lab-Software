<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Appointments and booking (addendum 24). Raw PostgreSQL DDL: composite (company_id,id) tenant FKs, CHECKs, partial unique indexes.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Bookable things of one branch: imaging modalities / rooms (capacity per slot) and phlebotomist home-collection routes (zone, charge, daily cap).
CREATE TABLE appointment_resources (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    kind varchar(10) NOT NULL CHECK (kind IN ('modality','room','route')),
    code varchar(30) NOT NULL,
    name varchar(150) NOT NULL,
    modality varchar(15) CHECK (modality IS NULL OR modality IN ('ultrasound','xray','ecg','echo','doppler','ct','mri','other')),
    capacity_per_slot smallint NOT NULL DEFAULT 1 CHECK (capacity_per_slot BETWEEN 1 AND 500),
    daily_capacity smallint CHECK (daily_capacity IS NULL OR daily_capacity BETWEEN 1 AND 5000),
    zone_areas text,
    zone_charge numeric(14,2) NOT NULL DEFAULT 0 CHECK (zone_charge >= 0),
    user_id uuid,
    sort_order integer NOT NULL DEFAULT 0,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, user_id) REFERENCES users (company_id, id)
);
CREATE UNIQUE INDEX appointment_resources_code_uq ON appointment_resources (branch_id, lower(code)) WHERE deleted_at IS NULL;
CREATE INDEX appointment_resources_branch_idx ON appointment_resources (company_id, branch_id, kind) WHERE deleted_at IS NULL;
CREATE INDEX appointment_resources_user_idx ON appointment_resources (company_id, user_id) WHERE user_id IS NOT NULL;

-- Working hours: one row per weekday window. Scope = branch (default), collection centre, or one resource. channel = which kind of booking it serves.
CREATE TABLE appointment_schedules (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    collection_centre_id uuid,
    resource_id uuid,
    channel varchar(8) NOT NULL DEFAULT 'lab' CHECK (channel IN ('lab','home','imaging')),
    weekday smallint NOT NULL CHECK (weekday BETWEEN 0 AND 6),
    opens_at time NOT NULL,
    closes_at time NOT NULL,
    slot_minutes smallint NOT NULL DEFAULT 30 CHECK (slot_minutes BETWEEN 5 AND 240),
    capacity smallint NOT NULL DEFAULT 1 CHECK (capacity BETWEEN 1 AND 500),
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, collection_centre_id) REFERENCES collection_centres (company_id, id),
    FOREIGN KEY (company_id, resource_id) REFERENCES appointment_resources (company_id, id) ON DELETE CASCADE,
    CHECK (closes_at > opens_at)
);
CREATE INDEX appointment_schedules_lookup_idx ON appointment_schedules (company_id, branch_id, channel, weekday);
CREATE INDEX appointment_schedules_centre_idx ON appointment_schedules (company_id, collection_centre_id) WHERE collection_centre_id IS NOT NULL;
CREATE INDEX appointment_schedules_resource_idx ON appointment_schedules (company_id, resource_id) WHERE resource_id IS NOT NULL;

-- Holidays / closed days. resource_id NULL = the whole branch (or centre) is closed.
CREATE TABLE appointment_blackouts (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    collection_centre_id uuid,
    resource_id uuid,
    date_from date NOT NULL,
    date_to date NOT NULL,
    reason varchar(150) NOT NULL,
    created_by uuid,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, collection_centre_id) REFERENCES collection_centres (company_id, id),
    FOREIGN KEY (company_id, resource_id) REFERENCES appointment_resources (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    CHECK (date_to >= date_from)
);
CREATE INDEX appointment_blackouts_range_idx ON appointment_blackouts (company_id, branch_id, date_from, date_to);
CREATE INDEX appointment_blackouts_creator_idx ON appointment_blackouts (company_id, created_by) WHERE created_by IS NOT NULL;

-- One row per branch: public booking switch (OFF by default), signed-link version (bump = old links die), limits, reminder behaviour.
CREATE TABLE appointment_settings (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    public_booking_enabled boolean NOT NULL DEFAULT false,
    public_link_version integer NOT NULL DEFAULT 1,
    public_types jsonb NOT NULL DEFAULT '["lab_visit","home_collection"]',
    min_notice_minutes integer NOT NULL DEFAULT 60 CHECK (min_notice_minutes BETWEEN 0 AND 43200),
    max_advance_days integer NOT NULL DEFAULT 30 CHECK (max_advance_days BETWEEN 1 AND 365),
    public_cancel_cutoff_minutes integer NOT NULL DEFAULT 120 CHECK (public_cancel_cutoff_minutes BETWEEN 0 AND 43200),
    send_confirmation boolean NOT NULL DEFAULT true,
    send_reminders boolean NOT NULL DEFAULT true,
    channels jsonb NOT NULL DEFAULT '["whatsapp","sms","email"]',
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id)
);
CREATE UNIQUE INDEX appointment_settings_branch_uq ON appointment_settings (branch_id);

-- Mutex rows for capacity: every booking locks the (scope, day) row FOR UPDATE, then counts live appointments. scope = resource, centre or branch.
CREATE TABLE appointment_day_locks (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    scope_kind varchar(8) NOT NULL CHECK (scope_kind IN ('resource','centre','branch')),
    scope_id uuid NOT NULL,
    lock_date date NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id)
);
CREATE UNIQUE INDEX appointment_day_locks_uq ON appointment_day_locks (company_id, scope_kind, scope_id, lock_date);
CREATE INDEX appointment_day_locks_branch_idx ON appointment_day_locks (company_id, branch_id);

CREATE TABLE appointments (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    appointment_no varchar(30) NOT NULL,
    patient_id uuid NOT NULL,
    type varchar(16) NOT NULL CHECK (type IN ('lab_visit','home_collection','centre_visit','corporate','imaging')),
    source varchar(10) NOT NULL DEFAULT 'phone' CHECK (source IN ('phone','walk_in','whatsapp','web_link','corporate','portal')),
    status varchar(12) NOT NULL DEFAULT 'requested' CHECK (status IN ('requested','confirmed','reminded','rescheduled','arrived','dispatched','collected','completed','cancelled','no_show')),
    appointment_date date NOT NULL,
    slot_start time NOT NULL,
    slot_end time NOT NULL,
    starts_at timestamptz NOT NULL,
    resource_id uuid,
    collection_centre_id uuid,
    corporate_client_id uuid,
    referrer_id uuid,
    contact_phone text,
    address text,
    city varchar(100),
    latitude numeric(9,6) CHECK (latitude BETWEEN -90 AND 90),
    longitude numeric(9,6) CHECK (longitude BETWEEN -180 AND 180),
    zone varchar(150),
    visit_charge numeric(14,2) NOT NULL DEFAULT 0 CHECK (visit_charge >= 0),
    estimated_total numeric(14,2) NOT NULL DEFAULT 0 CHECK (estimated_total >= 0),
    advance_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (advance_amount >= 0),
    advance_method varchar(15) CHECK (advance_method IS NULL OR advance_method IN ('cash','card','bank_transfer','cheque','wallet','online')),
    advance_reference varchar(80),
    advance_received_at timestamptz,
    advance_received_by uuid,
    notes text,
    capacity_override_reason varchar(255),
    capacity_overridden_by uuid,
    order_id uuid,
    converted_at timestamptz,
    converted_by uuid,
    confirmed_at timestamptz,
    arrived_at timestamptz,
    dispatched_at timestamptz,
    collected_at timestamptz,
    completed_at timestamptz,
    no_show_at timestamptz,
    cancelled_at timestamptz,
    cancelled_by uuid,
    cancel_reason varchar(255),
    reschedule_count smallint NOT NULL DEFAULT 0,
    created_by uuid,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, patient_id) REFERENCES patients (company_id, id),
    FOREIGN KEY (company_id, resource_id) REFERENCES appointment_resources (company_id, id),
    FOREIGN KEY (company_id, collection_centre_id) REFERENCES collection_centres (company_id, id),
    FOREIGN KEY (company_id, corporate_client_id) REFERENCES corporate_clients (company_id, id),
    FOREIGN KEY (company_id, referrer_id) REFERENCES referrers (company_id, id),
    FOREIGN KEY (company_id, order_id) REFERENCES orders (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, cancelled_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, converted_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, advance_received_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, capacity_overridden_by) REFERENCES users (company_id, id),
    CHECK (slot_end > slot_start),
    CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL)),
    CHECK (type <> 'home_collection' OR address IS NOT NULL),
    CHECK (type <> 'centre_visit' OR collection_centre_id IS NOT NULL),
    CHECK (type <> 'corporate' OR corporate_client_id IS NOT NULL)
);
CREATE UNIQUE INDEX appointments_no_uq ON appointments (branch_id, appointment_no);
CREATE INDEX appointments_day_idx ON appointments (company_id, branch_id, appointment_date, status);
CREATE INDEX appointments_patient_idx ON appointments (company_id, patient_id, appointment_date DESC);
CREATE INDEX appointments_resource_day_idx ON appointments (company_id, resource_id, appointment_date) WHERE resource_id IS NOT NULL AND status NOT IN ('cancelled','no_show');
CREATE INDEX appointments_centre_day_idx ON appointments (company_id, collection_centre_id, appointment_date) WHERE collection_centre_id IS NOT NULL AND status NOT IN ('cancelled','no_show');
CREATE INDEX appointments_reminder_idx ON appointments (starts_at) WHERE status IN ('requested','confirmed','reminded','rescheduled');
CREATE INDEX appointments_referrer_idx ON appointments (company_id, referrer_id) WHERE referrer_id IS NOT NULL;
CREATE INDEX appointments_corporate_idx ON appointments (company_id, corporate_client_id) WHERE corporate_client_id IS NOT NULL;
CREATE INDEX appointments_order_idx ON appointments (company_id, order_id) WHERE order_id IS NOT NULL;
CREATE INDEX appointments_actor_idx ON appointments (company_id, created_by) WHERE created_by IS NOT NULL;
-- an order belongs to at most one appointment; the same patient cannot hold two live bookings at the same moment
CREATE UNIQUE INDEX appointments_order_uq ON appointments (order_id) WHERE order_id IS NOT NULL;
CREATE UNIQUE INDEX appointments_patient_slot_uq ON appointments (company_id, patient_id, appointment_date, slot_start) WHERE status NOT IN ('cancelled','no_show');

CREATE TABLE appointment_items (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    appointment_id uuid NOT NULL,
    item_type varchar(8) NOT NULL CHECK (item_type IN ('test','package')),
    test_id uuid,
    package_id uuid,
    est_price numeric(14,2) NOT NULL DEFAULT 0 CHECK (est_price >= 0),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, appointment_id) REFERENCES appointments (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, test_id) REFERENCES tests (company_id, id),
    FOREIGN KEY (company_id, package_id) REFERENCES packages (company_id, id),
    CHECK ((item_type = 'test' AND test_id IS NOT NULL AND package_id IS NULL) OR (item_type = 'package' AND package_id IS NOT NULL AND test_id IS NULL))
);
CREATE INDEX appointment_items_apt_idx ON appointment_items (company_id, appointment_id);
CREATE UNIQUE INDEX appointment_items_test_uq ON appointment_items (appointment_id, test_id) WHERE test_id IS NOT NULL;
CREATE UNIQUE INDEX appointment_items_package_uq ON appointment_items (appointment_id, package_id) WHERE package_id IS NOT NULL;
CREATE INDEX appointment_items_test_idx ON appointment_items (company_id, test_id) WHERE test_id IS NOT NULL;
CREATE INDEX appointment_items_package_idx ON appointment_items (company_id, package_id) WHERE package_id IS NOT NULL;

-- Who changed what and why. Append-only (trigger below).
CREATE TABLE appointment_status_history (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    appointment_id uuid NOT NULL,
    event varchar(20) NOT NULL,
    from_status varchar(12),
    to_status varchar(12),
    reason varchar(255),
    actor_id uuid,
    meta jsonb,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, appointment_id) REFERENCES appointments (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, actor_id) REFERENCES users (company_id, id)
);
CREATE INDEX appointment_status_history_apt_idx ON appointment_status_history (company_id, appointment_id, created_at);
CREATE INDEX appointment_status_history_actor_idx ON appointment_status_history (company_id, actor_id) WHERE actor_id IS NOT NULL;
CREATE OR REPLACE FUNCTION appointment_history_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' AND NOT EXISTS (SELECT 1 FROM appointments WHERE id = OLD.appointment_id) THEN
        RETURN OLD; -- cascade from a deleted appointment
    END IF;
    RAISE EXCEPTION 'appointment_status_history is append-only';
END $$;
CREATE TRIGGER appointment_status_history_immutable BEFORE UPDATE OR DELETE ON appointment_status_history FOR EACH ROW EXECUTE FUNCTION appointment_history_immutable();

-- Confirmations / reminders sent (or claimed): the unique key makes the scheduler exactly-once per appointment, kind and channel.
CREATE TABLE appointment_messages (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    appointment_id uuid NOT NULL,
    kind varchar(16) NOT NULL CHECK (kind IN ('confirmation','reminder_24h','reminder_2h','rescheduled','cancelled','manual')),
    channel varchar(10) NOT NULL CHECK (channel IN ('whatsapp','sms','email')),
    status varchar(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','sent','failed','link','skipped')),
    attempts smallint NOT NULL DEFAULT 0,
    notification_log_id uuid,
    error varchar(255),
    sent_by uuid,
    sent_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, appointment_id) REFERENCES appointments (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, notification_log_id) REFERENCES notification_logs (company_id, id),
    FOREIGN KEY (company_id, sent_by) REFERENCES users (company_id, id)
);
CREATE UNIQUE INDEX appointment_messages_once_uq ON appointment_messages (appointment_id, kind, channel) WHERE kind <> 'manual';
CREATE INDEX appointment_messages_apt_idx ON appointment_messages (company_id, appointment_id);
CREATE INDEX appointment_messages_log_idx ON appointment_messages (company_id, notification_log_id) WHERE notification_log_id IS NOT NULL;
CREATE INDEX appointment_messages_sender_idx ON appointment_messages (company_id, sent_by) WHERE sent_by IS NOT NULL;

-- A live order belongs to one appointment (a cancelled order releases it). Set by the conversion service in the same transaction.
ALTER TABLE orders ADD COLUMN appointment_id uuid;
ALTER TABLE orders ADD CONSTRAINT orders_appointment_fk FOREIGN KEY (company_id, appointment_id) REFERENCES appointments (company_id, id);
CREATE UNIQUE INDEX orders_live_appointment_uq ON orders (appointment_id) WHERE appointment_id IS NOT NULL AND status <> 'cancelled';
SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE orders DROP COLUMN IF EXISTS appointment_id CASCADE');

        foreach (['appointment_messages', 'appointment_status_history', 'appointment_items', 'appointments', 'appointment_day_locks', 'appointment_settings', 'appointment_blackouts', 'appointment_schedules', 'appointment_resources'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table} CASCADE");
        }
        DB::statement('DROP FUNCTION IF EXISTS appointment_history_immutable()');
    }
};
