<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw PostgreSQL DDL: composite (company_id,id) FKs, CHECKs and partial indexes are not expressible in Blueprint.
// Laravel wraps each migration in a transaction on PostgreSQL, so every file is all-or-nothing.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- One row per (order line, parameter). Result rows are never overwritten after verification:
-- corrections go to result_amendments. The value and the reference range are SNAPSHOTS (ranges change over time).
-- Order/branch/patient are reached through order_item_id (no redundant columns), company_id is the tenant key.
-- SCALING: this is the biggest table. Plan: hash-partition by company_id or range by created_at when > ~200M rows
-- (then PK becomes (company_id,id,...) and the FK from result_amendments is re-pointed); BRIN/partial indexes keep it fast until then.
CREATE TABLE results (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    order_item_id uuid NOT NULL,
    parameter_id uuid NOT NULL,
    sample_id uuid,
    instrument_id uuid,
    value_text varchar(2000),
    value_numeric numeric(18,6),
    unit_snapshot varchar(30),
    flag varchar(15) CHECK (flag IN ('normal','low','high','critical_low','critical_high','abnormal')),
    is_critical boolean GENERATED ALWAYS AS (flag IN ('critical_low','critical_high')) STORED,
    reference_range_id uuid,
    ref_low numeric(18,6), ref_high numeric(18,6),
    ref_critical_low numeric(18,6), ref_critical_high numeric(18,6),
    ref_text varchar(255),
    -- pending (no value) -> draft (prefilled defaults awaiting "Confirm section") -> entered -> verified -> approved; amended = corrected after release
    status varchar(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','draft','entered','verified','approved','amended')),
    remarks varchar(500),
    entered_by uuid,   entered_at timestamptz,
    verified_by uuid,  verified_at timestamptz,
    approved_by uuid,  approved_at timestamptz,
    critical_notified_to varchar(150),
    critical_notified_at timestamptz,
    critical_notified_by uuid,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    UNIQUE (order_item_id, parameter_id),
    FOREIGN KEY (company_id, order_item_id) REFERENCES order_items (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, parameter_id) REFERENCES test_parameters (company_id, id),
    FOREIGN KEY (company_id, sample_id) REFERENCES samples (company_id, id),
    FOREIGN KEY (company_id, instrument_id) REFERENCES instruments (company_id, id),
    FOREIGN KEY (company_id, reference_range_id) REFERENCES reference_ranges (company_id, id),
    CHECK (status = 'pending' OR (value_text IS NOT NULL OR value_numeric IS NOT NULL)),
    -- a draft is machine/system prefilled: nobody has taken responsibility for it yet
    CHECK (status IN ('pending','draft') OR (entered_by IS NOT NULL AND entered_at IS NOT NULL)),
    CHECK (status NOT IN ('verified','approved','amended') OR (verified_by IS NOT NULL AND verified_at IS NOT NULL)),
    CHECK (status NOT IN ('approved','amended') OR (approved_by IS NOT NULL AND approved_at IS NOT NULL))
);
CREATE INDEX results_parameter_idx ON results (company_id, parameter_id);
CREATE INDEX results_sample_idx ON results (company_id, sample_id) WHERE sample_id IS NOT NULL;
CREATE INDEX results_instrument_idx ON results (company_id, instrument_id) WHERE instrument_id IS NOT NULL;
CREATE INDEX results_range_idx ON results (company_id, reference_range_id) WHERE reference_range_id IS NOT NULL;
-- verification / approval queues
CREATE INDEX results_queue_idx ON results (company_id, status, entered_at) WHERE status IN ('entered','verified');
-- critical values not yet phoned through
CREATE INDEX results_critical_idx ON results (company_id, entered_at) WHERE is_critical AND critical_notified_at IS NULL;
-- patient trend charts: a parameter's numeric history, index-only
CREATE INDEX results_trend_idx ON results (company_id, parameter_id, entered_at DESC) INCLUDE (value_numeric, flag) WHERE value_numeric IS NOT NULL AND status IN ('approved','amended');
CREATE INDEX results_entered_by_idx ON results (entered_by) WHERE entered_by IS NOT NULL;
CREATE INDEX results_verified_by_idx ON results (verified_by) WHERE verified_by IS NOT NULL;
CREATE INDEX results_approved_by_idx ON results (approved_by) WHERE approved_by IS NOT NULL;
CREATE INDEX results_critical_by_idx ON results (critical_notified_by) WHERE critical_notified_by IS NOT NULL;

-- append-only history of corrections to released results; old_* is what was printed before
CREATE TABLE result_amendments (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    result_id uuid NOT NULL,
    old_value_text varchar(2000), old_value_numeric numeric(18,6), old_flag varchar(15),
    new_value_text varchar(2000), new_value_numeric numeric(18,6), new_flag varchar(15),
    reason varchar(500) NOT NULL,
    amended_by uuid NOT NULL,
    amended_at timestamptz NOT NULL DEFAULT now(),
    approved_by uuid,
    approved_at timestamptz,
    FOREIGN KEY (company_id, result_id) REFERENCES results (company_id, id),
    CHECK (length(btrim(reason)) > 0),
    CHECK (new_value_text IS NOT NULL OR new_value_numeric IS NOT NULL)
);
CREATE INDEX result_amendments_result_idx ON result_amendments (company_id, result_id, amended_at DESC);
CREATE INDEX result_amendments_amended_by_idx ON result_amendments (amended_by);
CREATE INDEX result_amendments_approved_by_idx ON result_amendments (approved_by) WHERE approved_by IS NOT NULL;

-- versioned, signed PDF. An amendment produces version n+1 and marks n superseded; PDFs are never edited in place.
CREATE TABLE reports (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    order_id uuid NOT NULL,
    version integer NOT NULL DEFAULT 1 CHECK (version >= 1),
    report_template_id uuid,
    status varchar(10) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','final','superseded','cancelled')),
    is_partial boolean NOT NULL DEFAULT false,
    language varchar(5) NOT NULL DEFAULT 'en' CHECK (language IN ('en','ur','en_ur')),
    pdf_disk varchar(30), pdf_path varchar(500), pdf_sha256 char(64),
    signed_by uuid,
    signed_at timestamptz,
    generated_by uuid,
    generated_at timestamptz NOT NULL DEFAULT now(),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    UNIQUE (order_id, version),
    FOREIGN KEY (company_id, order_id) REFERENCES orders (company_id, id),
    FOREIGN KEY (company_id, report_template_id) REFERENCES report_templates (company_id, id),
    CHECK (status <> 'final' OR (pdf_path IS NOT NULL AND signed_by IS NOT NULL AND signed_at IS NOT NULL))
);
-- exactly one current report per order
CREATE UNIQUE INDEX reports_one_final_uq ON reports (order_id) WHERE status = 'final';
CREATE INDEX reports_order_idx ON reports (company_id, order_id);
CREATE INDEX reports_template_idx ON reports (company_id, report_template_id) WHERE report_template_id IS NOT NULL;
CREATE INDEX reports_signed_by_idx ON reports (signed_by) WHERE signed_by IS NOT NULL;
CREATE INDEX reports_generated_by_idx ON reports (generated_by) WHERE generated_by IS NOT NULL;

CREATE TABLE report_deliveries (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    report_id uuid NOT NULL,
    channel varchar(10) NOT NULL CHECK (channel IN ('print','email','sms','whatsapp','download','portal')),
    recipient varchar(190),
    status varchar(10) NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','sent','delivered','failed')),
    attempts smallint NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    last_error text,
    notification_log_id uuid,
    delivered_at timestamptz,
    created_by uuid,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, report_id) REFERENCES reports (company_id, id),
    FOREIGN KEY (company_id, notification_log_id) REFERENCES notification_logs (company_id, id),
    CHECK (channel IN ('print','download','portal') OR recipient IS NOT NULL)
);
CREATE INDEX report_deliveries_report_idx ON report_deliveries (company_id, report_id);
CREATE INDEX report_deliveries_notification_idx ON report_deliveries (company_id, notification_log_id) WHERE notification_log_id IS NOT NULL;
CREATE INDEX report_deliveries_pending_idx ON report_deliveries (company_id, created_at) WHERE status IN ('queued','failed');
CREATE INDEX report_deliveries_created_by_idx ON report_deliveries (created_by) WHERE created_by IS NOT NULL;
-- Actor columns must belong to the same company as the row (MATCH SIMPLE: NULL actor = no check).
ALTER TABLE results ADD CONSTRAINT results_entered_by_user_fk FOREIGN KEY (company_id, entered_by) REFERENCES users (company_id, id);
ALTER TABLE results ADD CONSTRAINT results_verified_by_user_fk FOREIGN KEY (company_id, verified_by) REFERENCES users (company_id, id);
ALTER TABLE results ADD CONSTRAINT results_approved_by_user_fk FOREIGN KEY (company_id, approved_by) REFERENCES users (company_id, id);
ALTER TABLE results ADD CONSTRAINT results_critical_notified_by_user_fk FOREIGN KEY (company_id, critical_notified_by) REFERENCES users (company_id, id);
ALTER TABLE result_amendments ADD CONSTRAINT result_amendments_amended_by_user_fk FOREIGN KEY (company_id, amended_by) REFERENCES users (company_id, id);
ALTER TABLE result_amendments ADD CONSTRAINT result_amendments_approved_by_user_fk FOREIGN KEY (company_id, approved_by) REFERENCES users (company_id, id);
ALTER TABLE reports ADD CONSTRAINT reports_signed_by_user_fk FOREIGN KEY (company_id, signed_by) REFERENCES users (company_id, id);
ALTER TABLE reports ADD CONSTRAINT reports_generated_by_user_fk FOREIGN KEY (company_id, generated_by) REFERENCES users (company_id, id);
ALTER TABLE report_deliveries ADD CONSTRAINT report_deliveries_created_by_user_fk FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id);
SQL);
    }

    public function down(): void
    {
        foreach (['report_deliveries', 'reports', 'result_amendments', 'results'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table} CASCADE");
        }
    }
};
