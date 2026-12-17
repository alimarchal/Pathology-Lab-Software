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
-- A cashier has at most one open drawer; expected/counted cash are written at close (snapshot of that moment).
CREATE TABLE cashier_shifts (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    branch_id bigint NOT NULL,
    user_id bigint NOT NULL,
    status varchar(6) NOT NULL DEFAULT 'open' CHECK (status IN ('open','closed')),
    opened_at timestamptz NOT NULL DEFAULT now(),
    opening_cash numeric(14,2) NOT NULL DEFAULT 0 CHECK (opening_cash >= 0),
    closed_at timestamptz,
    expected_cash numeric(14,2),
    counted_cash numeric(14,2) CHECK (counted_cash >= 0),
    variance numeric(14,2) GENERATED ALWAYS AS (counted_cash - expected_cash) STORED,
    notes text,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    CHECK ((status = 'closed') = (closed_at IS NOT NULL AND counted_cash IS NOT NULL AND expected_cash IS NOT NULL))
);
CREATE UNIQUE INDEX cashier_shifts_one_open_uq ON cashier_shifts (user_id) WHERE status = 'open';
CREATE INDEX cashier_shifts_branch_idx ON cashier_shifts (company_id, branch_id, opened_at DESC);

-- Header totals subtotal/discount_total/tax_total/amount_paid are caches written in the same transaction as the lines/payments
-- (a document's money must be frozen at issue time); balance and total are generated so they cannot drift.
CREATE TABLE invoices (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    ulid char(26) NOT NULL UNIQUE,
    company_id bigint NOT NULL REFERENCES companies (id),
    branch_id bigint NOT NULL,
    invoice_no varchar(30) NOT NULL,
    order_id bigint,
    patient_id bigint,
    corporate_client_id bigint,
    status varchar(15) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','issued','partially_paid','paid','void')),
    issued_at timestamptz,
    due_date date,
    subtotal numeric(14,2) NOT NULL DEFAULT 0 CHECK (subtotal >= 0),
    discount_total numeric(14,2) NOT NULL DEFAULT 0 CHECK (discount_total >= 0),
    tax_total numeric(14,2) NOT NULL DEFAULT 0 CHECK (tax_total >= 0),
    total numeric(14,2) GENERATED ALWAYS AS (subtotal - discount_total + tax_total) STORED,
    amount_paid numeric(14,2) NOT NULL DEFAULT 0 CHECK (amount_paid >= 0),
    balance numeric(14,2) GENERATED ALWAYS AS (subtotal - discount_total + tax_total - amount_paid) STORED,
    notes text,
    voided_at timestamptz,
    voided_by bigint,
    void_reason varchar(255),
    created_by bigint,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, order_id) REFERENCES orders (company_id, id),
    FOREIGN KEY (company_id, patient_id) REFERENCES patients (company_id, id),
    FOREIGN KEY (company_id, corporate_client_id) REFERENCES corporate_clients (company_id, id),
    CHECK (num_nonnulls(patient_id, corporate_client_id) >= 1),
    CHECK (discount_total <= subtotal),
    CHECK (status = 'void' OR amount_paid <= subtotal - discount_total + tax_total),
    CHECK ((status = 'void') = (voided_at IS NOT NULL)),
    CHECK (status = 'draft' OR issued_at IS NOT NULL)
);
CREATE UNIQUE INDEX invoices_no_uq ON invoices (branch_id, invoice_no);
CREATE INDEX invoices_order_idx ON invoices (company_id, order_id) WHERE order_id IS NOT NULL;
CREATE INDEX invoices_patient_idx ON invoices (company_id, patient_id, issued_at DESC) WHERE patient_id IS NOT NULL;
CREATE INDEX invoices_corporate_idx ON invoices (company_id, corporate_client_id, issued_at DESC) WHERE corporate_client_id IS NOT NULL;
CREATE INDEX invoices_branch_date_idx ON invoices (company_id, branch_id, issued_at DESC);
-- receivables ageing: only unsettled invoices
CREATE INDEX invoices_outstanding_idx ON invoices (company_id, due_date) INCLUDE (balance) WHERE status IN ('issued','partially_paid');
CREATE INDEX invoices_created_by_idx ON invoices (created_by) WHERE created_by IS NOT NULL;
CREATE INDEX invoices_voided_by_idx ON invoices (voided_by) WHERE voided_by IS NOT NULL;

-- description/unit_price/tax_rate are SNAPSHOTS of what the customer was charged.
CREATE TABLE invoice_items (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    invoice_id bigint NOT NULL,
    order_item_id bigint,
    description varchar(255) NOT NULL,
    quantity numeric(10,2) NOT NULL DEFAULT 1 CHECK (quantity > 0),
    unit_price numeric(14,2) NOT NULL CHECK (unit_price >= 0),
    discount_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (discount_amount >= 0),
    tax_rate numeric(5,2) NOT NULL DEFAULT 0 CHECK (tax_rate BETWEEN 0 AND 100),
    tax_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (tax_amount >= 0),
    line_total numeric(14,2) GENERATED ALWAYS AS (round(quantity * unit_price, 2) - discount_amount + tax_amount) STORED,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, invoice_id) REFERENCES invoices (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, order_item_id) REFERENCES order_items (company_id, id),
    CHECK (discount_amount <= round(quantity * unit_price, 2))
);
CREATE INDEX invoice_items_invoice_idx ON invoice_items (company_id, invoice_id);
CREATE INDEX invoice_items_order_item_idx ON invoice_items (company_id, order_item_id) WHERE order_item_id IS NOT NULL;

-- every discount needs a reason; above the approval threshold the approver is mandatory (enforced by service + approved_at)
CREATE TABLE discounts (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    invoice_id bigint NOT NULL,
    invoice_item_id bigint,
    mode varchar(7) NOT NULL CHECK (mode IN ('percent','amount')),
    value numeric(14,4) NOT NULL CHECK (value > 0),
    amount numeric(14,2) NOT NULL CHECK (amount > 0),
    reason varchar(255) NOT NULL CHECK (length(btrim(reason)) > 0),
    requested_by bigint NOT NULL,
    approved_by bigint,
    approved_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, invoice_id) REFERENCES invoices (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, invoice_item_id) REFERENCES invoice_items (company_id, id) ON DELETE CASCADE,
    CHECK (mode <> 'percent' OR value <= 100),
    CHECK ((approved_by IS NULL) = (approved_at IS NULL))
);
CREATE INDEX discounts_invoice_idx ON discounts (company_id, invoice_id);
CREATE INDEX discounts_item_idx ON discounts (company_id, invoice_item_id) WHERE invoice_item_id IS NOT NULL;
CREATE INDEX discounts_requested_by_idx ON discounts (requested_by);
CREATE INDEX discounts_approved_by_idx ON discounts (approved_by) WHERE approved_by IS NOT NULL;

-- Payment with invoice_id NULL = advance / on-account receipt (patient or corporate). Wrong receipts are voided, not deleted.
CREATE TABLE payments (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    branch_id bigint NOT NULL,
    receipt_no varchar(30) NOT NULL,
    invoice_id bigint,
    patient_id bigint,
    corporate_client_id bigint,
    shift_id bigint,
    method varchar(15) NOT NULL CHECK (method IN ('cash','card','bank_transfer','cheque','wallet','online')),
    amount numeric(14,2) NOT NULL CHECK (amount > 0),
    status varchar(6) NOT NULL DEFAULT 'posted' CHECK (status IN ('posted','void')),
    reference varchar(100),
    received_at timestamptz NOT NULL DEFAULT now(),
    received_by bigint NOT NULL,
    voided_at timestamptz,
    voided_by bigint,
    void_reason varchar(255),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, invoice_id) REFERENCES invoices (company_id, id),
    FOREIGN KEY (company_id, patient_id) REFERENCES patients (company_id, id),
    FOREIGN KEY (company_id, corporate_client_id) REFERENCES corporate_clients (company_id, id),
    FOREIGN KEY (company_id, shift_id) REFERENCES cashier_shifts (company_id, id),
    CHECK (invoice_id IS NOT NULL OR num_nonnulls(patient_id, corporate_client_id) >= 1),
    CHECK ((status = 'void') = (voided_at IS NOT NULL)),
    CHECK (method <> 'cash' OR shift_id IS NOT NULL)
);
CREATE UNIQUE INDEX payments_receipt_uq ON payments (branch_id, receipt_no);
CREATE INDEX payments_invoice_idx ON payments (company_id, invoice_id) WHERE invoice_id IS NOT NULL;
CREATE INDEX payments_patient_idx ON payments (company_id, patient_id) WHERE patient_id IS NOT NULL;
CREATE INDEX payments_corporate_idx ON payments (company_id, corporate_client_id) WHERE corporate_client_id IS NOT NULL;
CREATE INDEX payments_shift_idx ON payments (company_id, shift_id) WHERE shift_id IS NOT NULL;
CREATE INDEX payments_branch_date_idx ON payments (company_id, branch_id, received_at DESC);
CREATE INDEX payments_received_by_idx ON payments (received_by);
CREATE INDEX payments_voided_by_idx ON payments (voided_by) WHERE voided_by IS NOT NULL;

CREATE TABLE refunds (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    branch_id bigint NOT NULL,
    refund_no varchar(30) NOT NULL,
    payment_id bigint NOT NULL,
    shift_id bigint,
    method varchar(15) NOT NULL CHECK (method IN ('cash','card','bank_transfer','cheque','wallet','online')),
    amount numeric(14,2) NOT NULL CHECK (amount > 0),
    reason varchar(255) NOT NULL CHECK (length(btrim(reason)) > 0),
    refunded_at timestamptz NOT NULL DEFAULT now(),
    created_by bigint NOT NULL,
    approved_by bigint NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, payment_id) REFERENCES payments (company_id, id),
    FOREIGN KEY (company_id, shift_id) REFERENCES cashier_shifts (company_id, id),
    CHECK (method <> 'cash' OR shift_id IS NOT NULL),
    CHECK (approved_by <> created_by)
);
CREATE UNIQUE INDEX refunds_no_uq ON refunds (branch_id, refund_no);
CREATE INDEX refunds_payment_idx ON refunds (company_id, payment_id);
CREATE INDEX refunds_shift_idx ON refunds (company_id, shift_id) WHERE shift_id IS NOT NULL;
CREATE INDEX refunds_branch_date_idx ON refunds (company_id, branch_id, refunded_at DESC);
CREATE INDEX refunds_created_by_idx ON refunds (created_by);
CREATE INDEX refunds_approved_by_idx ON refunds (approved_by);

-- total_amount is the sum of the linked referrer_commissions (cache written in the payout transaction)
CREATE TABLE commission_payouts (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    branch_id bigint NOT NULL,
    payout_no varchar(30) NOT NULL,
    referrer_id bigint NOT NULL,
    period_from date NOT NULL,
    period_to date NOT NULL,
    total_amount numeric(14,2) NOT NULL CHECK (total_amount >= 0),
    method varchar(15) NOT NULL CHECK (method IN ('cash','card','bank_transfer','cheque','wallet','online')),
    status varchar(6) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','paid','void')),
    paid_at timestamptz,
    paid_by bigint,
    reference varchar(100),
    notes text,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, referrer_id) REFERENCES referrers (company_id, id),
    CHECK (period_to >= period_from),
    CHECK ((status = 'paid') = (paid_at IS NOT NULL))
);
CREATE UNIQUE INDEX commission_payouts_no_uq ON commission_payouts (branch_id, payout_no);
CREATE INDEX commission_payouts_referrer_idx ON commission_payouts (company_id, referrer_id, period_to DESC);
CREATE INDEX commission_payouts_paid_by_idx ON commission_payouts (paid_by) WHERE paid_by IS NOT NULL;

-- rate_type/rate/basis_amount are SNAPSHOTS of the rule used at accrual time; later rule edits never change earned commission.
-- Branch and referrer-independent facts (invoice, branch) are reached through invoice_item_id.
CREATE TABLE referrer_commissions (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    referrer_id bigint NOT NULL,
    invoice_item_id bigint NOT NULL,
    rule_id bigint,
    payout_id bigint,
    basis_amount numeric(14,2) NOT NULL CHECK (basis_amount >= 0),
    rate_type varchar(10) NOT NULL CHECK (rate_type IN ('percent','fixed')),
    rate numeric(10,4) NOT NULL CHECK (rate >= 0),
    commission_amount numeric(14,2) NOT NULL CHECK (commission_amount >= 0),
    status varchar(10) NOT NULL DEFAULT 'accrued' CHECK (status IN ('accrued','approved','paid','cancelled')),
    accrued_at timestamptz NOT NULL DEFAULT now(),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, referrer_id) REFERENCES referrers (company_id, id),
    FOREIGN KEY (company_id, invoice_item_id) REFERENCES invoice_items (company_id, id),
    FOREIGN KEY (company_id, rule_id) REFERENCES referrer_commission_rules (company_id, id),
    FOREIGN KEY (company_id, payout_id) REFERENCES commission_payouts (company_id, id),
    CHECK ((status = 'paid') = (payout_id IS NOT NULL))
);
-- an invoice line earns commission for a referrer once
CREATE UNIQUE INDEX referrer_commissions_item_uq ON referrer_commissions (invoice_item_id, referrer_id) WHERE status <> 'cancelled';
-- payout screen: unpaid commission per referrer
CREATE INDEX referrer_commissions_unpaid_idx ON referrer_commissions (company_id, referrer_id, accrued_at) INCLUDE (commission_amount) WHERE status IN ('accrued','approved');
CREATE INDEX referrer_commissions_rule_idx ON referrer_commissions (company_id, rule_id) WHERE rule_id IS NOT NULL;
CREATE INDEX referrer_commissions_payout_idx ON referrer_commissions (company_id, payout_id) WHERE payout_id IS NOT NULL;
-- Actor columns must belong to the same company as the row (MATCH SIMPLE: NULL actor = no check).
ALTER TABLE cashier_shifts ADD CONSTRAINT cashier_shifts_user_id_user_fk FOREIGN KEY (company_id, user_id) REFERENCES users (company_id, id);
ALTER TABLE invoices ADD CONSTRAINT invoices_voided_by_user_fk FOREIGN KEY (company_id, voided_by) REFERENCES users (company_id, id);
ALTER TABLE invoices ADD CONSTRAINT invoices_created_by_user_fk FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id);
ALTER TABLE discounts ADD CONSTRAINT discounts_requested_by_user_fk FOREIGN KEY (company_id, requested_by) REFERENCES users (company_id, id);
ALTER TABLE discounts ADD CONSTRAINT discounts_approved_by_user_fk FOREIGN KEY (company_id, approved_by) REFERENCES users (company_id, id);
ALTER TABLE payments ADD CONSTRAINT payments_received_by_user_fk FOREIGN KEY (company_id, received_by) REFERENCES users (company_id, id);
ALTER TABLE payments ADD CONSTRAINT payments_voided_by_user_fk FOREIGN KEY (company_id, voided_by) REFERENCES users (company_id, id);
ALTER TABLE refunds ADD CONSTRAINT refunds_created_by_user_fk FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id);
ALTER TABLE refunds ADD CONSTRAINT refunds_approved_by_user_fk FOREIGN KEY (company_id, approved_by) REFERENCES users (company_id, id);
ALTER TABLE commission_payouts ADD CONSTRAINT commission_payouts_paid_by_user_fk FOREIGN KEY (company_id, paid_by) REFERENCES users (company_id, id);
SQL);
    }

    public function down(): void
    {
        foreach (['referrer_commissions', 'commission_payouts', 'refunds', 'payments', 'discounts', 'invoice_items', 'invoices', 'cashier_shifts'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table} CASCADE");
        }
    }
};
