<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Insurance & claims (optional module, off by default per company). Raw PostgreSQL DDL like the other module migrations: composite (company_id, id)
// tenant FKs, CHECKs, partial unique indexes. Every FK has a supporting index (ForeignKeyIndexTest), every actor column is a composite FK to users.
//
//   payers        insurers -> insurer_panels (contract) -> insurance_plans (product) ; panel_test_rules (per test / package / department coverage + contract price)
//   coverage      insurance_policies (holder + validity) -> patient_coverages (member) ; coverage_verifications (who/when/reference) ; preauthorizations (+ items)
//   billing       order_coverages (+ lines): the insurer / patient split of ONE order, frozen at billing; invoices.insurer_share / insurer_id carry it to accounting
//   claims        claims (+ lines, events) ; claim_submissions (+ items) = the monthly / weekly batch sent to an insurer
//   money         insurer_remittances (+ allocations) = payment advice ; claim_write_offs ; denial_reasons = managed reason codes
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE insurers (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    code varchar(30) NOT NULL,
    name varchar(200) NOT NULL,
    kind varchar(20) NOT NULL DEFAULT 'private_insurer' CHECK (kind IN ('private_insurer','tpa','government_scheme','employer','takaful')),
    contact_person varchar(150), phone varchar(30), email varchar(190), claims_email varchar(190), address text, city varchar(100), ntn varchar(30), portal_url varchar(255),
    notes text,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id)
);
CREATE UNIQUE INDEX insurers_code_uq ON insurers (company_id, lower(code)) WHERE deleted_at IS NULL;

-- A panel agreement: the contract with one insurer. Price = the contract price list, else the standard price minus discount_percent; per-test rules refine both.
CREATE TABLE insurer_panels (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    insurer_id uuid NOT NULL,
    code varchar(30) NOT NULL,
    name varchar(200) NOT NULL,
    effective_from date NOT NULL,
    effective_to date,
    price_list_id uuid,
    discount_percent numeric(5,2) NOT NULL DEFAULT 0 CHECK (discount_percent BETWEEN 0 AND 100),
    copay_type varchar(7) NOT NULL DEFAULT 'none' CHECK (copay_type IN ('none','percent','fixed')),
    copay_value numeric(14,2) NOT NULL DEFAULT 0 CHECK (copay_value >= 0),
    copay_cap numeric(14,2) CHECK (copay_cap IS NULL OR copay_cap >= 0),
    preauth_policy varchar(9) NOT NULL DEFAULT 'per_test' CHECK (preauth_policy IN ('never','per_test','always','threshold')),
    preauth_threshold numeric(14,2) CHECK (preauth_threshold IS NULL OR preauth_threshold >= 0),
    credit_period_days smallint NOT NULL DEFAULT 30 CHECK (credit_period_days BETWEEN 0 AND 365),
    submission_window_days smallint NOT NULL DEFAULT 30 CHECK (submission_window_days BETWEEN 1 AND 365),
    submission_cadence varchar(9) NOT NULL DEFAULT 'monthly' CHECK (submission_cadence IN ('per_claim','weekly','monthly')),
    terms text,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, insurer_id) REFERENCES insurers (company_id, id),
    FOREIGN KEY (company_id, price_list_id) REFERENCES price_lists (company_id, id),
    CHECK (effective_to IS NULL OR effective_to >= effective_from),
    CHECK (copay_type <> 'percent' OR copay_value <= 100),
    CHECK (preauth_policy <> 'threshold' OR preauth_threshold IS NOT NULL)
);
CREATE UNIQUE INDEX insurer_panels_code_uq ON insurer_panels (company_id, insurer_id, lower(code)) WHERE deleted_at IS NULL;
CREATE INDEX insurer_panels_insurer_idx ON insurer_panels (company_id, insurer_id);
CREATE INDEX insurer_panels_price_list_idx ON insurer_panels (company_id, price_list_id) WHERE price_list_id IS NOT NULL;

-- A plan / product of a panel (e.g. "Gold", "Employees"): its own copay and limits; NULL copay = inherit the panel's.
CREATE TABLE insurance_plans (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    panel_id uuid NOT NULL,
    code varchar(30) NOT NULL,
    name varchar(200) NOT NULL,
    copay_type varchar(7) CHECK (copay_type IN ('none','percent','fixed')),
    copay_value numeric(14,2) CHECK (copay_value >= 0),
    annual_limit numeric(14,2) CHECK (annual_limit IS NULL OR annual_limit >= 0),
    per_visit_limit numeric(14,2) CHECK (per_visit_limit IS NULL OR per_visit_limit >= 0),
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, panel_id) REFERENCES insurer_panels (company_id, id),
    CHECK (copay_type IS NULL OR copay_value IS NOT NULL),
    CHECK (copay_type IS DISTINCT FROM 'percent' OR copay_value <= 100)
);
CREATE UNIQUE INDEX insurance_plans_code_uq ON insurance_plans (company_id, panel_id, lower(code)) WHERE deleted_at IS NULL;
CREATE INDEX insurance_plans_panel_idx ON insurance_plans (company_id, panel_id);

-- Coverage of one subject (a test, a package or a whole department) under a panel. NULL contract_price = use the panel price.
CREATE TABLE panel_test_rules (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    panel_id uuid NOT NULL,
    test_id uuid,
    package_id uuid,
    department_id uuid,
    coverage varchar(8) NOT NULL DEFAULT 'covered' CHECK (coverage IN ('covered','excluded','preauth')),
    contract_price numeric(14,2) CHECK (contract_price IS NULL OR contract_price >= 0),
    note varchar(255),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, panel_id) REFERENCES insurer_panels (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, test_id) REFERENCES tests (company_id, id),
    FOREIGN KEY (company_id, package_id) REFERENCES packages (company_id, id),
    FOREIGN KEY (company_id, department_id) REFERENCES departments (company_id, id),
    CHECK (num_nonnulls(test_id, package_id, department_id) = 1),
    CHECK (contract_price IS NULL OR department_id IS NULL)
);
CREATE UNIQUE INDEX panel_test_rules_test_uq ON panel_test_rules (panel_id, test_id) WHERE test_id IS NOT NULL;
CREATE UNIQUE INDEX panel_test_rules_package_uq ON panel_test_rules (panel_id, package_id) WHERE package_id IS NOT NULL;
CREATE UNIQUE INDEX panel_test_rules_department_uq ON panel_test_rules (panel_id, department_id) WHERE department_id IS NOT NULL;
CREATE INDEX panel_test_rules_panel_idx ON panel_test_rules (company_id, panel_id);
CREATE INDEX panel_test_rules_test_idx ON panel_test_rules (company_id, test_id) WHERE test_id IS NOT NULL;
CREATE INDEX panel_test_rules_package_idx ON panel_test_rules (company_id, package_id) WHERE package_id IS NOT NULL;
CREATE INDEX panel_test_rules_department_idx ON panel_test_rules (company_id, department_id) WHERE department_id IS NOT NULL;

-- The policy: who holds it, which plan, how long. family_limit = a floater shared by every member.
CREATE TABLE insurance_policies (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    plan_id uuid NOT NULL,
    policy_no varchar(60) NOT NULL,
    holder_name varchar(200) NOT NULL,
    employer_name varchar(200),
    valid_from date NOT NULL,
    valid_to date NOT NULL,
    family_limit numeric(14,2) CHECK (family_limit IS NULL OR family_limit >= 0),
    status varchar(9) NOT NULL DEFAULT 'active' CHECK (status IN ('active','suspended','cancelled')),
    notes text,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, plan_id) REFERENCES insurance_plans (company_id, id),
    CHECK (valid_to >= valid_from)
);
CREATE UNIQUE INDEX insurance_policies_no_uq ON insurance_policies (company_id, plan_id, lower(policy_no));
CREATE INDEX insurance_policies_plan_idx ON insurance_policies (company_id, plan_id);

-- A patient's membership of a policy. The CNIC stays on the (encrypted) patient row, never copied here.
CREATE TABLE patient_coverages (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    patient_id uuid NOT NULL,
    policy_id uuid NOT NULL,
    member_no varchar(60) NOT NULL,
    relationship varchar(7) NOT NULL DEFAULT 'self' CHECK (relationship IN ('self','spouse','child','parent','sibling','other')),
    employee_id varchar(60),
    valid_from date NOT NULL,
    valid_to date NOT NULL,
    copay_type varchar(7) CHECK (copay_type IN ('none','percent','fixed')),
    copay_value numeric(14,2) CHECK (copay_value >= 0),
    annual_limit numeric(14,2) CHECK (annual_limit IS NULL OR annual_limit >= 0),
    is_primary boolean NOT NULL DEFAULT false,
    status varchar(10) NOT NULL DEFAULT 'active' CHECK (status IN ('active','suspended','terminated')),
    notes text,
    created_by uuid,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, patient_id) REFERENCES patients (company_id, id),
    FOREIGN KEY (company_id, policy_id) REFERENCES insurance_policies (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    CHECK (valid_to >= valid_from),
    CHECK (copay_type IS NULL OR copay_value IS NOT NULL),
    CHECK (copay_type IS DISTINCT FROM 'percent' OR copay_value <= 100)
);
CREATE UNIQUE INDEX patient_coverages_member_uq ON patient_coverages (company_id, policy_id, lower(member_no));
CREATE UNIQUE INDEX patient_coverages_primary_uq ON patient_coverages (company_id, patient_id) WHERE is_primary AND status = 'active';
CREATE INDEX patient_coverages_patient_idx ON patient_coverages (company_id, patient_id);
CREATE INDEX patient_coverages_policy_idx ON patient_coverages (company_id, policy_id);
CREATE INDEX patient_coverages_created_by_idx ON patient_coverages (company_id, created_by) WHERE created_by IS NOT NULL;

-- Append-only record of every eligibility check ("manual" today; method 'api' is reserved for a future gateway).
CREATE TABLE coverage_verifications (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    patient_coverage_id uuid NOT NULL,
    verified_by uuid NOT NULL,
    verified_at timestamptz NOT NULL DEFAULT now(),
    method varchar(6) NOT NULL DEFAULT 'manual' CHECK (method IN ('manual','phone','portal','api')),
    result varchar(13) NOT NULL CHECK (result IN ('active','inactive','not_found','limit_reached')),
    reference varchar(100),
    reported_limit_remaining numeric(14,2) CHECK (reported_limit_remaining IS NULL OR reported_limit_remaining >= 0),
    notes varchar(500),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, patient_coverage_id) REFERENCES patient_coverages (company_id, id),
    FOREIGN KEY (company_id, verified_by) REFERENCES users (company_id, id)
);
CREATE INDEX coverage_verifications_coverage_idx ON coverage_verifications (company_id, patient_coverage_id, verified_at DESC);
CREATE INDEX coverage_verifications_branch_idx ON coverage_verifications (company_id, branch_id);
CREATE INDEX coverage_verifications_by_idx ON coverage_verifications (company_id, verified_by);

CREATE TABLE preauthorizations (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    preauth_no varchar(30) NOT NULL,
    patient_coverage_id uuid NOT NULL,
    status varchar(18) NOT NULL DEFAULT 'requested' CHECK (status IN ('requested','approved','partially_approved','rejected','expired','cancelled')),
    requested_by uuid NOT NULL,
    requested_at timestamptz NOT NULL DEFAULT now(),
    estimated_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (estimated_amount >= 0),
    insurer_reference varchar(100),
    approval_code varchar(60),
    approved_amount numeric(14,2) CHECK (approved_amount IS NULL OR approved_amount >= 0),
    valid_until date,
    decided_by uuid,
    decided_at timestamptz,
    decision_note varchar(500),
    notes text,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, patient_coverage_id) REFERENCES patient_coverages (company_id, id),
    FOREIGN KEY (company_id, requested_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, decided_by) REFERENCES users (company_id, id),
    CHECK (status NOT IN ('approved','partially_approved') OR (approval_code IS NOT NULL AND approved_amount IS NOT NULL AND valid_until IS NOT NULL AND decided_at IS NOT NULL))
);
CREATE UNIQUE INDEX preauthorizations_no_uq ON preauthorizations (company_id, preauth_no);
CREATE INDEX preauthorizations_coverage_idx ON preauthorizations (company_id, patient_coverage_id, requested_at DESC);
CREATE INDEX preauthorizations_branch_idx ON preauthorizations (company_id, branch_id, status);
CREATE INDEX preauthorizations_requested_by_idx ON preauthorizations (company_id, requested_by);
CREATE INDEX preauthorizations_decided_by_idx ON preauthorizations (company_id, decided_by) WHERE decided_by IS NOT NULL;
CREATE INDEX preauthorizations_expiry_idx ON preauthorizations (company_id, valid_until) WHERE status IN ('approved','partially_approved');

CREATE TABLE preauthorization_items (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    preauth_id uuid NOT NULL,
    test_id uuid,
    package_id uuid,
    description varchar(255) NOT NULL,
    quoted_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (quoted_amount >= 0),
    decision varchar(8) NOT NULL DEFAULT 'pending' CHECK (decision IN ('pending','approved','rejected')),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, preauth_id) REFERENCES preauthorizations (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, test_id) REFERENCES tests (company_id, id),
    FOREIGN KEY (company_id, package_id) REFERENCES packages (company_id, id),
    CHECK (num_nonnulls(test_id, package_id) = 1)
);
CREATE INDEX preauthorization_items_preauth_idx ON preauthorization_items (company_id, preauth_id);
CREATE INDEX preauthorization_items_test_idx ON preauthorization_items (company_id, test_id) WHERE test_id IS NOT NULL;
CREATE INDEX preauthorization_items_package_idx ON preauthorization_items (company_id, package_id) WHERE package_id IS NOT NULL;

-- The insurer / patient split of ONE order, frozen at billing (prices, copay terms and the limit left are snapshots).
CREATE TABLE order_coverages (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    order_id uuid NOT NULL,
    invoice_id uuid NOT NULL,
    patient_coverage_id uuid NOT NULL,
    preauth_id uuid,
    status varchar(9) NOT NULL DEFAULT 'active' CHECK (status IN ('active','cancelled')),
    service_date date NOT NULL,
    price_basis varchar(11) NOT NULL CHECK (price_basis IN ('standard','panel_list','percent_off')),
    copay_type varchar(7) NOT NULL CHECK (copay_type IN ('none','percent','fixed')),
    copay_value numeric(14,2) NOT NULL DEFAULT 0 CHECK (copay_value >= 0),
    billed_total numeric(14,2) NOT NULL CHECK (billed_total >= 0),
    copay_total numeric(14,2) NOT NULL DEFAULT 0 CHECK (copay_total >= 0),
    over_limit_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (over_limit_amount >= 0),
    insurer_share numeric(14,2) NOT NULL CHECK (insurer_share >= 0),
    patient_share numeric(14,2) NOT NULL CHECK (patient_share >= 0),
    created_by uuid NOT NULL,
    cancelled_at timestamptz,
    cancel_reason varchar(255),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, order_id) REFERENCES orders (company_id, id),
    FOREIGN KEY (company_id, invoice_id) REFERENCES invoices (company_id, id),
    FOREIGN KEY (company_id, patient_coverage_id) REFERENCES patient_coverages (company_id, id),
    FOREIGN KEY (company_id, preauth_id) REFERENCES preauthorizations (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    CHECK (insurer_share + patient_share = billed_total),
    CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL))
);
CREATE UNIQUE INDEX order_coverages_order_uq ON order_coverages (company_id, order_id) WHERE status = 'active';
CREATE INDEX order_coverages_order_idx ON order_coverages (company_id, order_id);
CREATE INDEX order_coverages_invoice_idx ON order_coverages (company_id, invoice_id);
CREATE INDEX order_coverages_coverage_idx ON order_coverages (company_id, patient_coverage_id, service_date);
CREATE INDEX order_coverages_preauth_idx ON order_coverages (company_id, preauth_id) WHERE preauth_id IS NOT NULL;
CREATE INDEX order_coverages_branch_idx ON order_coverages (company_id, branch_id, service_date DESC);
CREATE INDEX order_coverages_created_by_idx ON order_coverages (company_id, created_by);

CREATE TABLE order_coverage_lines (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    order_coverage_id uuid NOT NULL,
    order_item_id uuid NOT NULL,
    test_id uuid,
    package_id uuid,
    description varchar(255) NOT NULL,
    standard_price numeric(14,2) NOT NULL CHECK (standard_price >= 0),
    contract_price numeric(14,2) NOT NULL CHECK (contract_price >= 0),
    coverage varchar(8) NOT NULL CHECK (coverage IN ('covered','excluded')),
    exclusion_reason varchar(20) CHECK (exclusion_reason IN ('panel_rule','preauth_rejected','limit_reached')),
    preauth_status varchar(12) NOT NULL DEFAULT 'not_required' CHECK (preauth_status IN ('not_required','approved','missing','rejected')),
    copay_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (copay_amount >= 0),
    insurer_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (insurer_amount >= 0),
    patient_amount numeric(14,2) NOT NULL CHECK (patient_amount >= 0),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, order_coverage_id) REFERENCES order_coverages (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, order_item_id) REFERENCES order_items (company_id, id),
    FOREIGN KEY (company_id, test_id) REFERENCES tests (company_id, id),
    FOREIGN KEY (company_id, package_id) REFERENCES packages (company_id, id),
    CHECK (insurer_amount + patient_amount = contract_price),
    CHECK (coverage = 'covered' OR insurer_amount = 0)
);
CREATE UNIQUE INDEX order_coverage_lines_item_uq ON order_coverage_lines (company_id, order_item_id);
CREATE INDEX order_coverage_lines_coverage_idx ON order_coverage_lines (company_id, order_coverage_id);
CREATE INDEX order_coverage_lines_test_idx ON order_coverage_lines (company_id, test_id) WHERE test_id IS NOT NULL;
CREATE INDEX order_coverage_lines_package_idx ON order_coverage_lines (company_id, package_id) WHERE package_id IS NOT NULL;

CREATE TABLE denial_reasons (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    code varchar(20) NOT NULL,
    name varchar(200) NOT NULL,
    category varchar(15) NOT NULL DEFAULT 'other' CHECK (category IN ('eligibility','coverage','preauth','documentation','pricing','duplicate','timely_filing','clinical','other')),
    is_appealable boolean NOT NULL DEFAULT true,
    sort_order smallint NOT NULL DEFAULT 0,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id)
);
CREATE UNIQUE INDEX denial_reasons_code_uq ON denial_reasons (company_id, lower(code));

-- insurer_id is a copy of the panel's insurer taken when the claim is created (the aging and the party sub-ledger read it constantly); it never changes.
CREATE TABLE claims (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    claim_no varchar(30) NOT NULL,
    order_coverage_id uuid NOT NULL,
    invoice_id uuid NOT NULL,
    insurer_id uuid NOT NULL,
    patient_id uuid NOT NULL,
    patient_coverage_id uuid NOT NULL,
    status varchar(18) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','ready','submitted','acknowledged','under_review','approved','partially_approved','rejected','appealed','resubmitted','paid','partially_paid','closed','cancelled')),
    service_date date NOT NULL,
    submit_by date NOT NULL,
    billed_amount numeric(14,2) NOT NULL CHECK (billed_amount >= 0),
    approved_amount numeric(14,2) CHECK (approved_amount IS NULL OR approved_amount >= 0),
    rejected_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (rejected_amount >= 0),
    paid_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (paid_amount >= 0),
    written_off_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (written_off_amount >= 0),
    outstanding numeric(14,2) GENERATED ALWAYS AS (billed_amount - paid_amount - written_off_amount) STORED,
    insurer_claim_ref varchar(80),
    ready_at timestamptz,
    submitted_at timestamptz,
    closed_at timestamptz,
    cancelled_at timestamptz,
    appeal_count smallint NOT NULL DEFAULT 0,
    duplicate_override_reason varchar(255),
    late_override_reason varchar(255),
    notes text,
    created_by uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, order_coverage_id) REFERENCES order_coverages (company_id, id),
    FOREIGN KEY (company_id, invoice_id) REFERENCES invoices (company_id, id),
    FOREIGN KEY (company_id, insurer_id) REFERENCES insurers (company_id, id),
    FOREIGN KEY (company_id, patient_id) REFERENCES patients (company_id, id),
    FOREIGN KEY (company_id, patient_coverage_id) REFERENCES patient_coverages (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    CHECK (paid_amount + written_off_amount <= billed_amount),
    CHECK (approved_amount IS NULL OR approved_amount <= billed_amount),
    CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL)),
    CHECK ((status = 'closed') = (closed_at IS NOT NULL))
);
CREATE UNIQUE INDEX claims_no_uq ON claims (company_id, claim_no);
-- the duplicate-claim guard: an order's coverage may feed one live claim only
CREATE UNIQUE INDEX claims_live_order_uq ON claims (company_id, order_coverage_id) WHERE status <> 'cancelled';
CREATE INDEX claims_order_coverage_idx ON claims (company_id, order_coverage_id);
CREATE INDEX claims_invoice_idx ON claims (company_id, invoice_id);
CREATE INDEX claims_insurer_idx ON claims (company_id, insurer_id, status);
CREATE INDEX claims_patient_idx ON claims (company_id, patient_id, service_date DESC);
CREATE INDEX claims_coverage_idx ON claims (company_id, patient_coverage_id);
CREATE INDEX claims_branch_idx ON claims (company_id, branch_id, status, service_date DESC);
CREATE INDEX claims_deadline_idx ON claims (company_id, submit_by) WHERE status IN ('draft','ready');
CREATE INDEX claims_open_idx ON claims (company_id, insurer_id, submitted_at) WHERE status NOT IN ('draft','ready','closed','cancelled');
CREATE INDEX claims_created_by_idx ON claims (company_id, created_by);

CREATE TABLE claim_lines (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    claim_id uuid NOT NULL,
    order_coverage_line_id uuid NOT NULL,
    description varchar(255) NOT NULL,
    billed_amount numeric(14,2) NOT NULL CHECK (billed_amount > 0),
    approved_amount numeric(14,2) CHECK (approved_amount IS NULL OR approved_amount >= 0),
    rejected_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (rejected_amount >= 0),
    denial_reason_id uuid,
    note varchar(500),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, claim_id) REFERENCES claims (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, order_coverage_line_id) REFERENCES order_coverage_lines (company_id, id),
    FOREIGN KEY (company_id, denial_reason_id) REFERENCES denial_reasons (company_id, id),
    CHECK (approved_amount IS NULL OR approved_amount <= billed_amount)
);
-- a service line can never sit on two claims
CREATE UNIQUE INDEX claim_lines_coverage_line_uq ON claim_lines (company_id, order_coverage_line_id);
CREATE INDEX claim_lines_claim_idx ON claim_lines (company_id, claim_id);
CREATE INDEX claim_lines_denial_idx ON claim_lines (company_id, denial_reason_id) WHERE denial_reason_id IS NOT NULL;

CREATE TABLE claim_events (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    claim_id uuid NOT NULL,
    event varchar(24) NOT NULL,
    from_status varchar(18),
    to_status varchar(18) NOT NULL,
    denial_reason_id uuid,
    note varchar(500),
    actor_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, claim_id) REFERENCES claims (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, denial_reason_id) REFERENCES denial_reasons (company_id, id),
    FOREIGN KEY (company_id, actor_id) REFERENCES users (company_id, id)
);
CREATE INDEX claim_events_claim_idx ON claim_events (company_id, claim_id, created_at);
CREATE INDEX claim_events_denial_idx ON claim_events (company_id, denial_reason_id) WHERE denial_reason_id IS NOT NULL;
CREATE INDEX claim_events_actor_idx ON claim_events (company_id, actor_id);

-- A batch (monthly / weekly invoice) of claims sent to one insurer. A claim can appear in several batches over its life (resubmission).
CREATE TABLE claim_submissions (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    submission_no varchar(30) NOT NULL,
    insurer_id uuid NOT NULL,
    period_from date,
    period_to date,
    status varchar(9) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','submitted','cancelled')),
    method varchar(7) CHECK (method IN ('email','portal','courier','hand')),
    reference varchar(100),
    cover_note text,
    claim_count integer NOT NULL DEFAULT 0 CHECK (claim_count >= 0),
    total_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (total_amount >= 0),
    submitted_at timestamptz,
    submitted_by uuid,
    created_by uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, insurer_id) REFERENCES insurers (company_id, id),
    FOREIGN KEY (company_id, submitted_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    CHECK (period_to IS NULL OR period_from IS NULL OR period_to >= period_from),
    CHECK ((status = 'submitted') = (submitted_at IS NOT NULL))
);
CREATE UNIQUE INDEX claim_submissions_no_uq ON claim_submissions (company_id, submission_no);
CREATE INDEX claim_submissions_insurer_idx ON claim_submissions (company_id, insurer_id, created_at DESC);
CREATE INDEX claim_submissions_branch_idx ON claim_submissions (company_id, branch_id);
CREATE INDEX claim_submissions_submitted_by_idx ON claim_submissions (company_id, submitted_by) WHERE submitted_by IS NOT NULL;
CREATE INDEX claim_submissions_created_by_idx ON claim_submissions (company_id, created_by);

CREATE TABLE claim_submission_items (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    submission_id uuid NOT NULL,
    claim_id uuid NOT NULL,
    amount numeric(14,2) NOT NULL CHECK (amount >= 0),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, submission_id) REFERENCES claim_submissions (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, claim_id) REFERENCES claims (company_id, id)
);
CREATE UNIQUE INDEX claim_submission_items_uq ON claim_submission_items (company_id, submission_id, claim_id);
CREATE INDEX claim_submission_items_claim_idx ON claim_submission_items (company_id, claim_id);

-- Payment advice: money received from an insurer. The unapplied part is kept as an advance from that insurer and can be allocated later.
CREATE TABLE insurer_remittances (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    remittance_no varchar(30) NOT NULL,
    insurer_id uuid NOT NULL,
    received_on date NOT NULL,
    method varchar(13) NOT NULL DEFAULT 'bank_transfer' CHECK (method IN ('bank_transfer','cheque','online')),
    bank_account_id uuid,
    reference varchar(100) NOT NULL CHECK (length(btrim(reference)) > 0),
    amount numeric(14,2) NOT NULL CHECK (amount > 0),
    allocated_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (allocated_amount >= 0),
    unapplied_amount numeric(14,2) GENERATED ALWAYS AS (amount - allocated_amount) STORED,
    status varchar(6) NOT NULL DEFAULT 'posted' CHECK (status IN ('posted','void')),
    notes text,
    created_by uuid NOT NULL,
    voided_at timestamptz,
    voided_by uuid,
    void_reason varchar(255),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, insurer_id) REFERENCES insurers (company_id, id),
    FOREIGN KEY (company_id, bank_account_id) REFERENCES accounting_bank_accounts (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, voided_by) REFERENCES users (company_id, id),
    CHECK (allocated_amount <= amount),
    CHECK ((status = 'void') = (voided_at IS NOT NULL))
);
CREATE UNIQUE INDEX insurer_remittances_no_uq ON insurer_remittances (company_id, remittance_no);
-- the same advice (same reference from the same insurer) cannot be posted twice
CREATE UNIQUE INDEX insurer_remittances_ref_uq ON insurer_remittances (company_id, insurer_id, lower(reference)) WHERE status = 'posted';
CREATE INDEX insurer_remittances_insurer_idx ON insurer_remittances (company_id, insurer_id, received_on DESC);
CREATE INDEX insurer_remittances_branch_idx ON insurer_remittances (company_id, branch_id);
CREATE INDEX insurer_remittances_bank_idx ON insurer_remittances (company_id, bank_account_id) WHERE bank_account_id IS NOT NULL;
CREATE INDEX insurer_remittances_created_by_idx ON insurer_remittances (company_id, created_by);
CREATE INDEX insurer_remittances_voided_by_idx ON insurer_remittances (company_id, voided_by) WHERE voided_by IS NOT NULL;

CREATE TABLE remittance_allocations (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    remittance_id uuid NOT NULL,
    claim_id uuid NOT NULL,
    amount numeric(14,2) NOT NULL CHECK (amount > 0),
    shortfall_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (shortfall_amount >= 0),
    denial_reason_id uuid,
    created_by uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, remittance_id) REFERENCES insurer_remittances (company_id, id),
    FOREIGN KEY (company_id, claim_id) REFERENCES claims (company_id, id),
    FOREIGN KEY (company_id, denial_reason_id) REFERENCES denial_reasons (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id)
);
CREATE INDEX remittance_allocations_remittance_idx ON remittance_allocations (company_id, remittance_id);
CREATE INDEX remittance_allocations_claim_idx ON remittance_allocations (company_id, claim_id);
CREATE INDEX remittance_allocations_denial_idx ON remittance_allocations (company_id, denial_reason_id) WHERE denial_reason_id IS NOT NULL;
CREATE INDEX remittance_allocations_created_by_idx ON remittance_allocations (company_id, created_by);

-- Money the lab will not collect: contractual (agreed price cut / disallowance), short_pay (insurer paid less), bad_debt (cannot be collected).
CREATE TABLE claim_write_offs (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    claim_id uuid NOT NULL,
    kind varchar(11) NOT NULL CHECK (kind IN ('contractual','short_pay','bad_debt')),
    amount numeric(14,2) NOT NULL CHECK (amount > 0),
    reason varchar(255) NOT NULL CHECK (length(btrim(reason)) > 0),
    denial_reason_id uuid,
    approved_by uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, claim_id) REFERENCES claims (company_id, id),
    FOREIGN KEY (company_id, denial_reason_id) REFERENCES denial_reasons (company_id, id),
    FOREIGN KEY (company_id, approved_by) REFERENCES users (company_id, id)
);
CREATE INDEX claim_write_offs_claim_idx ON claim_write_offs (company_id, claim_id);
CREATE INDEX claim_write_offs_branch_idx ON claim_write_offs (company_id, branch_id);
CREATE INDEX claim_write_offs_denial_idx ON claim_write_offs (company_id, denial_reason_id) WHERE denial_reason_id IS NOT NULL;
CREATE INDEX claim_write_offs_approved_by_idx ON claim_write_offs (company_id, approved_by);

-- ---- billing: the insurer's share of an invoice. balance (what the PATIENT still owes) now excludes it.
DROP INDEX IF EXISTS invoices_outstanding_idx;
DROP INDEX IF EXISTS invoices_outstanding_branch_idx;
ALTER TABLE invoices DROP COLUMN balance;
ALTER TABLE invoices ADD COLUMN insurer_id uuid;
ALTER TABLE invoices ADD COLUMN insurer_share numeric(14,2) NOT NULL DEFAULT 0 CHECK (insurer_share >= 0);
ALTER TABLE invoices ADD COLUMN balance numeric(14,2) GENERATED ALWAYS AS (subtotal - discount_total + tax_total - amount_paid - insurer_share) STORED;
ALTER TABLE invoices ADD CONSTRAINT invoices_insurer_fk FOREIGN KEY (company_id, insurer_id) REFERENCES insurers (company_id, id);
ALTER TABLE invoices ADD CONSTRAINT invoices_insurer_share_chk CHECK (insurer_share = 0 OR insurer_id IS NOT NULL);
ALTER TABLE invoices ADD CONSTRAINT invoices_insurer_total_chk CHECK (status = 'void' OR insurer_share + amount_paid <= subtotal - discount_total + tax_total);
CREATE INDEX invoices_insurer_idx ON invoices (company_id, insurer_id) WHERE insurer_id IS NOT NULL;
CREATE INDEX invoices_outstanding_idx ON invoices (company_id, due_date) INCLUDE (balance) WHERE status IN ('issued','partially_paid');
CREATE INDEX invoices_outstanding_branch_idx ON invoices (company_id, branch_id, due_date) INCLUDE (balance) WHERE status IN ('issued', 'partially_paid');

-- ---- accounting: an insurer is a sub-ledger party like a patient or a corporate client
ALTER TABLE accounting_parties ADD COLUMN insurer_id uuid;
ALTER TABLE accounting_parties ADD CONSTRAINT accounting_parties_insurer_fk FOREIGN KEY (company_id, insurer_id) REFERENCES insurers (company_id, id);
DO $$
DECLARE c record;
BEGIN
    FOR c IN SELECT conname FROM pg_constraint WHERE conrelid = 'accounting_parties'::regclass AND contype = 'c' LOOP
        EXECUTE format('ALTER TABLE accounting_parties DROP CONSTRAINT %I', c.conname);
    END LOOP;
END $$;
ALTER TABLE accounting_parties ADD CONSTRAINT accounting_parties_type_chk CHECK (party_type IN ('patient','corporate','supplier','referrer','insurer'));
ALTER TABLE accounting_parties ADD CONSTRAINT accounting_parties_one_chk CHECK (num_nonnulls(patient_id, corporate_client_id, supplier_id, referrer_id, insurer_id) = 1);
ALTER TABLE accounting_parties ADD CONSTRAINT accounting_parties_match_chk CHECK ((party_type = 'patient') = (patient_id IS NOT NULL) AND (party_type = 'corporate') = (corporate_client_id IS NOT NULL)
    AND (party_type = 'supplier') = (supplier_id IS NOT NULL) AND (party_type = 'referrer') = (referrer_id IS NOT NULL) AND (party_type = 'insurer') = (insurer_id IS NOT NULL));
CREATE UNIQUE INDEX accounting_parties_insurer_uq ON accounting_parties (company_id, insurer_id) WHERE insurer_id IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        // the tables carry billing and ledger history: a rollback never drops them (restore from backup instead)
    }
};
