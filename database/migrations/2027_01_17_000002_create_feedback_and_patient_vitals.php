<?php

use App\Support\Rbac\DefaultRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Patient feedback (anonymous-by-token link, one response per token, expires) and body measurements for the optional smart report.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- A request is created for a delivered report; only sha256(secret) of the link is stored. The response table carries NO patient reference:
-- staff screens read ratings by branch and date only.
CREATE TABLE feedback_requests (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    order_id uuid NOT NULL,
    report_id uuid,
    token_hash char(64) NOT NULL,
    channel varchar(10) NOT NULL DEFAULT 'link' CHECK (channel IN ('link','email','sms','whatsapp','receipt')),
    expires_at timestamptz NOT NULL,
    answered_at timestamptz,
    created_by uuid,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, order_id) REFERENCES orders (company_id, id),
    FOREIGN KEY (company_id, report_id) REFERENCES reports (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id)
);
CREATE UNIQUE INDEX feedback_requests_token_uq ON feedback_requests (token_hash);
-- at most one live request per order: asking twice returns the same link
CREATE UNIQUE INDEX feedback_requests_order_uq ON feedback_requests (company_id, order_id);
CREATE INDEX feedback_requests_branch_idx ON feedback_requests (company_id, branch_id, created_at DESC);
CREATE INDEX feedback_requests_report_idx ON feedback_requests (company_id, report_id) WHERE report_id IS NOT NULL;
CREATE INDEX feedback_requests_created_by_idx ON feedback_requests (created_by) WHERE created_by IS NOT NULL;

CREATE TABLE feedback_responses (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    request_id uuid NOT NULL,
    rating smallint NOT NULL CHECK (rating BETWEEN 1 AND 5),
    comment varchar(1000),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, request_id) REFERENCES feedback_requests (company_id, id)
);
-- one response per token, enforced by the database
CREATE UNIQUE INDEX feedback_responses_request_uq ON feedback_responses (request_id);
CREATE INDEX feedback_responses_branch_date_idx ON feedback_responses (company_id, branch_id, created_at DESC);
CREATE INDEX feedback_responses_low_idx ON feedback_responses (company_id, created_at DESC) WHERE rating <= 2;

-- height / weight for BMI and BMR on the smart report. Never guessed: the smart page prints these only when a row exists.
CREATE TABLE patient_vitals (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    patient_id uuid NOT NULL,
    order_id uuid,
    height_cm numeric(5,1) CHECK (height_cm IS NULL OR height_cm BETWEEN 30 AND 250),
    weight_kg numeric(5,1) CHECK (weight_kg IS NULL OR weight_kg BETWEEN 1 AND 400),
    measured_at timestamptz NOT NULL DEFAULT now(),
    recorded_by uuid,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, patient_id) REFERENCES patients (company_id, id),
    FOREIGN KEY (company_id, order_id) REFERENCES orders (company_id, id),
    FOREIGN KEY (company_id, recorded_by) REFERENCES users (company_id, id),
    CHECK (height_cm IS NOT NULL OR weight_kg IS NOT NULL)
);
CREATE INDEX patient_vitals_patient_idx ON patient_vitals (company_id, patient_id, measured_at DESC);
CREATE INDEX patient_vitals_order_idx ON patient_vitals (company_id, order_id) WHERE order_id IS NOT NULL;
CREATE INDEX patient_vitals_recorded_by_idx ON patient_vitals (recorded_by) WHERE recorded_by IS NOT NULL;
SQL);

        DefaultRoles::upgradeExisting(null, createMissing: false);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS patient_vitals;
DROP TABLE IF EXISTS feedback_responses;
DROP TABLE IF EXISTS feedback_requests;
SQL);
    }
};
