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
CREATE TABLE corporate_clients (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    code varchar(30) NOT NULL, name varchar(200) NOT NULL,
    contact_person varchar(150), phone varchar(30), email varchar(190), address text,
    price_list_id bigint,
    credit_limit numeric(14,2) NOT NULL DEFAULT 0 CHECK (credit_limit >= 0),
    payment_terms_days smallint NOT NULL DEFAULT 30 CHECK (payment_terms_days >= 0),
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, price_list_id) REFERENCES price_lists (company_id, id)
);
CREATE UNIQUE INDEX corporate_clients_code_uq ON corporate_clients (company_id, lower(code)) WHERE deleted_at IS NULL;
CREATE INDEX corporate_clients_price_list_idx ON corporate_clients (company_id, price_list_id);

-- referring doctors / hospitals / agents. Their negotiated tariff, if any, is default_price_list_id.
CREATE TABLE referrers (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    code varchar(30) NOT NULL, name varchar(200) NOT NULL,
    kind varchar(10) NOT NULL DEFAULT 'doctor' CHECK (kind IN ('doctor','hospital','clinic','agent')),
    specialization varchar(120), qualification varchar(150), pmdc_no varchar(40),
    phone varchar(30), email varchar(190), address text,
    default_price_list_id bigint,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, default_price_list_id) REFERENCES price_lists (company_id, id)
);
CREATE UNIQUE INDEX referrers_code_uq ON referrers (company_id, lower(code)) WHERE deleted_at IS NULL;
CREATE INDEX referrers_price_list_idx ON referrers (company_id, default_price_list_id);
CREATE INDEX referrers_name_idx ON referrers (company_id, lower(name)) WHERE deleted_at IS NULL;

-- Most specific matching rule wins (test > department > all). The applied rate is copied to referrer_commissions.
CREATE TABLE referrer_commission_rules (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    referrer_id bigint NOT NULL,
    scope varchar(10) NOT NULL DEFAULT 'all' CHECK (scope IN ('all','department','test')),
    department_id bigint,
    test_id bigint,
    rate_type varchar(10) NOT NULL CHECK (rate_type IN ('percent','fixed')),
    rate numeric(10,4) NOT NULL CHECK (rate >= 0),
    basis varchar(5) NOT NULL DEFAULT 'net' CHECK (basis IN ('net','gross')),
    effective_from date NOT NULL DEFAULT CURRENT_DATE,
    effective_to date,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, referrer_id) REFERENCES referrers (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, department_id) REFERENCES departments (company_id, id),
    FOREIGN KEY (company_id, test_id) REFERENCES tests (company_id, id),
    CHECK (rate_type <> 'percent' OR rate <= 100),
    CHECK (effective_to IS NULL OR effective_to >= effective_from),
    CHECK ((scope = 'all'        AND department_id IS NULL     AND test_id IS NULL)
        OR (scope = 'department' AND department_id IS NOT NULL AND test_id IS NULL)
        OR (scope = 'test'       AND test_id IS NOT NULL       AND department_id IS NULL))
);
CREATE INDEX referrer_commission_rules_lookup_idx ON referrer_commission_rules (company_id, referrer_id, scope) WHERE is_active AND deleted_at IS NULL;
CREATE INDEX referrer_commission_rules_department_idx ON referrer_commission_rules (company_id, department_id) WHERE department_id IS NOT NULL;
CREATE INDEX referrer_commission_rules_test_idx ON referrer_commission_rules (company_id, test_id) WHERE test_id IS NOT NULL;

-- collection point that sends samples to a processing branch
CREATE TABLE collection_centres (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    branch_id bigint NOT NULL,
    code varchar(30) NOT NULL, name varchar(200) NOT NULL,
    contact_person varchar(150), phone varchar(30), address text, city varchar(100),
    price_list_id bigint,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, price_list_id) REFERENCES price_lists (company_id, id)
);
CREATE UNIQUE INDEX collection_centres_code_uq ON collection_centres (company_id, lower(code)) WHERE deleted_at IS NULL;
CREATE INDEX collection_centres_branch_idx ON collection_centres (company_id, branch_id);
CREATE INDEX collection_centres_price_list_idx ON collection_centres (company_id, price_list_id);

-- dob is the source of truth; age is derived (never stored). dob_is_estimated covers "age 45" walk-ins.
-- mrn comes from a company-wide number_sequence and is unique per company.
CREATE TABLE patients (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    ulid char(26) NOT NULL UNIQUE,
    company_id bigint NOT NULL REFERENCES companies (id),
    registered_branch_id bigint NOT NULL,
    mrn varchar(30) NOT NULL,
    name varchar(200) NOT NULL,
    sex varchar(6) NOT NULL CHECK (sex IN ('male','female','other')),
    dob date NOT NULL CHECK (dob <= CURRENT_DATE + 1),
    dob_is_estimated boolean NOT NULL DEFAULT false,
    cnic varchar(15),
    phone varchar(30),
    email varchar(190),
    address text, city varchar(100),
    guardian_name varchar(150),
    blood_group varchar(3) CHECK (blood_group IN ('A+','A-','B+','B-','AB+','AB-','O+','O-')),
    is_vip boolean NOT NULL DEFAULT false,
    is_infectious_risk boolean NOT NULL DEFAULT false,
    is_pregnant boolean NOT NULL DEFAULT false,
    is_difficult_draw boolean NOT NULL DEFAULT false,
    alert_note varchar(255),
    created_by bigint,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, registered_branch_id) REFERENCES branches (company_id, id),
    CHECK (NOT is_pregnant OR sex = 'female')
);
CREATE UNIQUE INDEX patients_mrn_uq ON patients (company_id, mrn);
CREATE INDEX patients_phone_idx ON patients (company_id, phone) WHERE deleted_at IS NULL;
CREATE INDEX patients_cnic_idx ON patients (company_id, cnic) WHERE cnic IS NOT NULL AND deleted_at IS NULL;
CREATE INDEX patients_branch_idx ON patients (company_id, registered_branch_id);
CREATE INDEX patients_created_by_idx ON patients (created_by);
CREATE INDEX patients_name_idx ON patients (company_id, lower(name) text_pattern_ops) WHERE deleted_at IS NULL;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'pg_trgm') THEN
        CREATE INDEX patients_name_trgm_idx ON patients USING gin (name gin_trgm_ops);
    END IF;
END $$;
-- Actor columns must belong to the same company as the row (MATCH SIMPLE: NULL actor = no check).
ALTER TABLE patients ADD CONSTRAINT patients_created_by_user_fk FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id);
SQL);
    }

    public function down(): void
    {
        foreach (['patients', 'collection_centres', 'referrer_commission_rules', 'referrers', 'corporate_clients'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table} CASCADE");
        }
    }
};
