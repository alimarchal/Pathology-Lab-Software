<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Section 22 (double-entry accounting). Ported design of alimarchal/laravel-chart-of-accounts-package: account types, chart of accounts,
// periods, journal entries + lines, party sub-ledger, banks, reconciliation. UUID v7 keys, company_id on every tenant row, composite
// tenant FKs, partial unique indexes and CHECKs. The enforcement triggers live in the next migration.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Global reference data (shared by every company, never written by tenants).
CREATE TABLE accounting_account_types (
    id uuid PRIMARY KEY,
    code varchar(12) NOT NULL UNIQUE,
    name varchar(40) NOT NULL,
    normal_balance varchar(6) NOT NULL CHECK (normal_balance IN ('debit','credit')),
    report_group varchar(15) NOT NULL CHECK (report_group IN ('BalanceSheet','IncomeStatement')),
    sort_order smallint NOT NULL
);

CREATE TABLE accounting_voucher_types (
    id uuid PRIMARY KEY,
    code varchar(4) NOT NULL UNIQUE,
    name varchar(60) NOT NULL,
    sort_order smallint NOT NULL
);

-- Chart of accounts: a tree per company. section drives the statement layout, cash_flow the cash-flow statement.
-- branch_id / department_id tag accounts that belong to one branch (cash drawer) or one department (revenue).
CREATE TABLE accounting_chart_of_accounts (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    parent_id uuid,
    account_type_id uuid NOT NULL REFERENCES accounting_account_types (id),
    code varchar(20) NOT NULL,
    name varchar(150) NOT NULL,
    name_ur varchar(150),
    normal_balance varchar(6) NOT NULL CHECK (normal_balance IN ('debit','credit')),
    is_group boolean NOT NULL DEFAULT false,
    is_contra boolean NOT NULL DEFAULT false,
    is_active boolean NOT NULL DEFAULT true,
    is_system boolean NOT NULL DEFAULT false,
    section varchar(24) NOT NULL CHECK (section IN ('current_asset','noncurrent_asset','current_liability','noncurrent_liability','equity',
        'revenue','contra_revenue','other_income','cost_of_services','operating_expense','other_expense')),
    cash_flow varchar(10) CHECK (cash_flow IN ('cash','operating','investing','financing')),
    branch_id uuid,
    department_id uuid,
    description text,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, parent_id) REFERENCES accounting_chart_of_accounts (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, department_id) REFERENCES departments (company_id, id),
    CHECK (parent_id IS NULL OR parent_id <> id)
);
CREATE UNIQUE INDEX accounting_coa_code_uq ON accounting_chart_of_accounts (company_id, lower(code));
CREATE INDEX accounting_coa_parent_idx ON accounting_chart_of_accounts (company_id, parent_id) WHERE parent_id IS NOT NULL;
CREATE INDEX accounting_coa_type_idx ON accounting_chart_of_accounts (company_id, account_type_id, code);
CREATE INDEX accounting_coa_branch_idx ON accounting_chart_of_accounts (company_id, branch_id) WHERE branch_id IS NOT NULL;
CREATE INDEX accounting_coa_department_idx ON accounting_chart_of_accounts (company_id, department_id) WHERE department_id IS NOT NULL;

-- Account roles: posting asks for a role (ar, cash, revenue per department ...), never for an account id.
CREATE TABLE accounting_account_roles (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    role varchar(40) NOT NULL CHECK (role ~ '^[a-z_]+$'),
    branch_id uuid,
    department_id uuid,
    account_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, department_id) REFERENCES departments (company_id, id),
    FOREIGN KEY (company_id, account_id) REFERENCES accounting_chart_of_accounts (company_id, id)
);
CREATE UNIQUE INDEX accounting_roles_scope_uq ON accounting_account_roles
    (company_id, role, COALESCE(branch_id, '00000000-0000-0000-0000-000000000000'::uuid), COALESCE(department_id, '00000000-0000-0000-0000-000000000000'::uuid));
CREATE INDEX accounting_roles_account_idx ON accounting_account_roles (company_id, account_id);

-- open: postings allowed. closed: nothing may be posted (reopen allowed). locked: permanently closed.
CREATE TABLE accounting_periods (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    name varchar(40) NOT NULL,
    starts_on date NOT NULL,
    ends_on date NOT NULL,
    status varchar(6) NOT NULL DEFAULT 'open' CHECK (status IN ('open','closed','locked')),
    closed_at timestamptz, closed_by uuid,
    locked_at timestamptz, locked_by uuid,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    CHECK (ends_on >= starts_on),
    CHECK ((status = 'open') = (closed_at IS NULL)),
    CHECK ((status = 'locked') = (locked_at IS NOT NULL)),
    FOREIGN KEY (company_id, closed_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, locked_by) REFERENCES users (company_id, id)
);
CREATE UNIQUE INDEX accounting_periods_start_uq ON accounting_periods (company_id, starts_on);
CREATE INDEX accounting_periods_range_idx ON accounting_periods (company_id, starts_on, ends_on);

-- Party sub-ledger: one row per patient / corporate client / supplier / referrer that ever hit the ledger. No names copied here
-- (reports join the source table), so PHI stays where it is encrypted and governed.
CREATE TABLE accounting_parties (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    party_type varchar(9) NOT NULL CHECK (party_type IN ('patient','corporate','supplier','referrer')),
    patient_id uuid, corporate_client_id uuid, supplier_id uuid, referrer_id uuid,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, patient_id) REFERENCES patients (company_id, id),
    FOREIGN KEY (company_id, corporate_client_id) REFERENCES corporate_clients (company_id, id),
    FOREIGN KEY (company_id, supplier_id) REFERENCES suppliers (company_id, id),
    FOREIGN KEY (company_id, referrer_id) REFERENCES referrers (company_id, id),
    CHECK (num_nonnulls(patient_id, corporate_client_id, supplier_id, referrer_id) = 1),
    CHECK ((party_type = 'patient') = (patient_id IS NOT NULL) AND (party_type = 'corporate') = (corporate_client_id IS NOT NULL)
       AND (party_type = 'supplier') = (supplier_id IS NOT NULL) AND (party_type = 'referrer') = (referrer_id IS NOT NULL))
);
CREATE UNIQUE INDEX accounting_parties_patient_uq ON accounting_parties (company_id, patient_id) WHERE patient_id IS NOT NULL;
CREATE UNIQUE INDEX accounting_parties_corporate_uq ON accounting_parties (company_id, corporate_client_id) WHERE corporate_client_id IS NOT NULL;
CREATE UNIQUE INDEX accounting_parties_supplier_uq ON accounting_parties (company_id, supplier_id) WHERE supplier_id IS NOT NULL;
CREATE UNIQUE INDEX accounting_parties_referrer_uq ON accounting_parties (company_id, referrer_id) WHERE referrer_id IS NOT NULL;

-- A journal entry is created as a draft, then posted (balanced, in an open period, numbered, hash-chained). A posted entry never changes:
-- it is reversed by a new entry. voucher_number is gapless per company + branch + voucher type + year (number_sequences row lock).
CREATE TABLE accounting_journal_entries (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    voucher_type_id uuid NOT NULL REFERENCES accounting_voucher_types (id),
    voucher_number varchar(40),
    entry_date date NOT NULL,
    accounting_period_id uuid NOT NULL,
    status varchar(6) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','posted')),
    entry_kind varchar(10) NOT NULL DEFAULT 'manual' CHECK (entry_kind IN ('manual','auto','adjustment','reversal','opening')),
    reference varchar(100),
    description varchar(500) NOT NULL,
    source_type varchar(40),
    source_id uuid,
    source_event varchar(60),
    reversal_of_id uuid,
    reversed_by_id uuid,
    reversed_at timestamptz,
    created_by uuid,
    posted_by uuid,
    posted_at timestamptz,
    chain_seq bigint,
    previous_hash char(64),
    entry_hash char(64),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, accounting_period_id) REFERENCES accounting_periods (company_id, id),
    FOREIGN KEY (company_id, reversal_of_id) REFERENCES accounting_journal_entries (company_id, id),
    FOREIGN KEY (company_id, reversed_by_id) REFERENCES accounting_journal_entries (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, posted_by) REFERENCES users (company_id, id),
    CHECK ((status = 'posted') = (posted_at IS NOT NULL AND voucher_number IS NOT NULL AND chain_seq IS NOT NULL AND entry_hash IS NOT NULL AND previous_hash IS NOT NULL)),
    CHECK ((source_type IS NULL) = (source_id IS NULL) AND (source_type IS NULL) = (source_event IS NULL)),
    CHECK ((entry_kind = 'reversal') = (reversal_of_id IS NOT NULL)),
    CHECK ((reversed_by_id IS NULL) = (reversed_at IS NULL)),
    CHECK (reversal_of_id IS NULL OR reversal_of_id <> id)
);
-- idempotent auto-posting: one entry per source document and event
CREATE UNIQUE INDEX accounting_je_source_uq ON accounting_journal_entries (company_id, source_type, source_id, source_event) WHERE source_type IS NOT NULL;
CREATE UNIQUE INDEX accounting_je_voucher_uq ON accounting_journal_entries (company_id, branch_id, voucher_type_id, voucher_number) WHERE voucher_number IS NOT NULL;
CREATE UNIQUE INDEX accounting_je_chain_uq ON accounting_journal_entries (company_id, chain_seq) WHERE chain_seq IS NOT NULL;
CREATE UNIQUE INDEX accounting_je_reversal_uq ON accounting_journal_entries (company_id, reversal_of_id) WHERE reversal_of_id IS NOT NULL;
CREATE INDEX accounting_je_date_idx ON accounting_journal_entries (company_id, entry_date DESC) WHERE status = 'posted';
CREATE INDEX accounting_je_branch_date_idx ON accounting_journal_entries (company_id, branch_id, entry_date DESC);
CREATE INDEX accounting_je_period_idx ON accounting_journal_entries (company_id, accounting_period_id);
CREATE INDEX accounting_je_source_idx ON accounting_journal_entries (company_id, source_type, source_id) WHERE source_type IS NOT NULL;
CREATE INDEX accounting_je_drafts_idx ON accounting_journal_entries (company_id, created_at DESC) WHERE status = 'draft';
CREATE INDEX accounting_je_created_by_idx ON accounting_journal_entries (created_by) WHERE created_by IS NOT NULL;
CREATE INDEX accounting_je_posted_by_idx ON accounting_journal_entries (posted_by) WHERE posted_by IS NOT NULL;

-- One side per line (CHECK). entry_date and is_posted are copies kept by triggers so every report is a single indexed scan of this table.
-- branch_id is the BRANCH dimension, department_id the COST CENTRE (= lab department), party_id the sub-ledger party,
-- ref_type/ref_id the sub-ledger document the line belongs to or settles (invoice, goods_receipt) for ageing.
CREATE TABLE accounting_journal_entry_lines (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    journal_entry_id uuid NOT NULL,
    line_no smallint NOT NULL CHECK (line_no > 0),
    account_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    department_id uuid,
    party_id uuid,
    ref_type varchar(30),
    ref_id uuid,
    debit numeric(16,2) NOT NULL DEFAULT 0,
    credit numeric(16,2) NOT NULL DEFAULT 0,
    description varchar(255),
    entry_date date NOT NULL,
    is_posted boolean NOT NULL DEFAULT false,
    UNIQUE (company_id, id),
    UNIQUE (journal_entry_id, line_no),
    FOREIGN KEY (company_id, journal_entry_id) REFERENCES accounting_journal_entries (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, account_id) REFERENCES accounting_chart_of_accounts (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, department_id) REFERENCES departments (company_id, id),
    FOREIGN KEY (company_id, party_id) REFERENCES accounting_parties (company_id, id),
    CHECK ((debit > 0 AND credit = 0) OR (credit > 0 AND debit = 0)),
    CHECK ((ref_type IS NULL) = (ref_id IS NULL))
);
CREATE INDEX accounting_jel_account_idx ON accounting_journal_entry_lines (company_id, account_id, entry_date) INCLUDE (debit, credit, branch_id, department_id) WHERE is_posted;
CREATE INDEX accounting_jel_branch_idx ON accounting_journal_entry_lines (company_id, branch_id, entry_date) INCLUDE (account_id, debit, credit, department_id) WHERE is_posted;
CREATE INDEX accounting_jel_department_idx ON accounting_journal_entry_lines (company_id, department_id, entry_date) INCLUDE (account_id, debit, credit, branch_id) WHERE is_posted AND department_id IS NOT NULL;
CREATE INDEX accounting_jel_party_idx ON accounting_journal_entry_lines (company_id, party_id, account_id) INCLUDE (debit, credit, entry_date, ref_type, ref_id) WHERE is_posted AND party_id IS NOT NULL;
CREATE INDEX accounting_jel_ref_idx ON accounting_journal_entry_lines (company_id, ref_type, ref_id) INCLUDE (account_id, debit, credit, party_id) WHERE ref_id IS NOT NULL;
CREATE INDEX accounting_jel_party_fk_idx ON accounting_journal_entry_lines (company_id, party_id) WHERE party_id IS NOT NULL;
CREATE INDEX accounting_jel_department_fk_idx ON accounting_journal_entry_lines (company_id, department_id) WHERE department_id IS NOT NULL;
CREATE INDEX accounting_jel_account_fk_idx ON accounting_journal_entry_lines (company_id, account_id);

-- Head of the hash chain per company. Locked FOR UPDATE by every posting, FIRST thing, so postings queue in one order (no deadlocks).
CREATE TABLE accounting_ledger_heads (
    company_id uuid PRIMARY KEY REFERENCES companies (id),
    last_seq bigint NOT NULL DEFAULT 0,
    last_hash char(64) NOT NULL DEFAULT '0000000000000000000000000000000000000000000000000000000000000000',
    updated_at timestamptz NOT NULL DEFAULT now()
);

-- Bank / cash / card-clearing / wallet accounts, each backed by exactly one chart account.
CREATE TABLE accounting_bank_accounts (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid,
    account_id uuid NOT NULL,
    kind varchar(13) NOT NULL DEFAULT 'bank' CHECK (kind IN ('bank','cash','card_clearing','wallet')),
    name varchar(150) NOT NULL,
    bank_name varchar(120), account_no varchar(40), iban varchar(34),
    is_default boolean NOT NULL DEFAULT false,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    UNIQUE (company_id, account_id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, account_id) REFERENCES accounting_chart_of_accounts (company_id, id)
);
CREATE INDEX accounting_bank_branch_idx ON accounting_bank_accounts (company_id, branch_id) WHERE branch_id IS NOT NULL;

-- Basic bank reconciliation: tick ledger lines against a statement balance; a line can be reconciled once.
CREATE TABLE accounting_reconciliations (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    bank_account_id uuid NOT NULL,
    statement_date date NOT NULL,
    statement_balance numeric(16,2) NOT NULL,
    book_balance numeric(16,2),
    status varchar(9) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','completed')),
    completed_at timestamptz, completed_by uuid,
    created_by uuid,
    notes varchar(500),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, bank_account_id) REFERENCES accounting_bank_accounts (company_id, id),
    FOREIGN KEY (company_id, completed_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    CHECK ((status = 'completed') = (completed_at IS NOT NULL))
);
CREATE INDEX accounting_recon_bank_idx ON accounting_reconciliations (company_id, bank_account_id, statement_date DESC);

CREATE TABLE accounting_reconciliation_lines (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    reconciliation_id uuid NOT NULL,
    journal_line_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, reconciliation_id) REFERENCES accounting_reconciliations (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, journal_line_id) REFERENCES accounting_journal_entry_lines (company_id, id)
);
CREATE UNIQUE INDEX accounting_recon_line_uq ON accounting_reconciliation_lines (company_id, journal_line_id);
CREATE INDEX accounting_recon_line_rec_idx ON accounting_reconciliation_lines (company_id, reconciliation_id);

-- Supplier payments (pay) and manual receipts from customers (receive) outside the billing screens. Voided, never deleted.
CREATE TABLE accounting_party_payments (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    party_id uuid NOT NULL,
    direction varchar(7) NOT NULL CHECK (direction IN ('pay','receive')),
    method varchar(15) NOT NULL CHECK (method IN ('cash','card','bank_transfer','cheque','wallet','online')),
    bank_account_id uuid,
    amount numeric(14,2) NOT NULL CHECK (amount > 0),
    paid_on date NOT NULL,
    reference varchar(100),
    notes varchar(500),
    status varchar(6) NOT NULL DEFAULT 'posted' CHECK (status IN ('posted','void')),
    voided_at timestamptz, voided_by uuid, void_reason varchar(255),
    created_by uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, party_id) REFERENCES accounting_parties (company_id, id),
    FOREIGN KEY (company_id, bank_account_id) REFERENCES accounting_bank_accounts (company_id, id),
    FOREIGN KEY (company_id, voided_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    CHECK ((status = 'void') = (voided_at IS NOT NULL))
);
CREATE INDEX accounting_pp_party_idx ON accounting_party_payments (company_id, party_id, paid_on DESC);
CREATE INDEX accounting_pp_branch_idx ON accounting_party_payments (company_id, branch_id, paid_on DESC);
CREATE INDEX accounting_pp_created_by_idx ON accounting_party_payments (created_by);
CREATE INDEX accounting_pp_bank_idx ON accounting_party_payments (company_id, bank_account_id) WHERE bank_account_id IS NOT NULL;
CREATE INDEX accounting_pp_voided_by_idx ON accounting_party_payments (voided_by) WHERE voided_by IS NOT NULL;
SQL);

        $types = [
            ['ASSET', 'Asset', 'debit', 'BalanceSheet', 1], ['LIABILITY', 'Liability', 'credit', 'BalanceSheet', 2], ['EQUITY', 'Equity', 'credit', 'BalanceSheet', 3],
            ['INCOME', 'Income', 'credit', 'IncomeStatement', 4], ['EXPENSE', 'Expense', 'debit', 'IncomeStatement', 5],
        ];
        foreach ($types as [$code, $name, $normal, $group, $sort]) {
            DB::table('accounting_account_types')->insert(['id' => Str::uuid7()->toString(), 'code' => $code, 'name' => $name, 'normal_balance' => $normal, 'report_group' => $group, 'sort_order' => $sort]);
        }

        $vouchers = ['JV' => 'Journal voucher', 'SV' => 'Sales (invoice) voucher', 'RV' => 'Receipt voucher', 'PV' => 'Payment voucher', 'PU' => 'Purchase (goods receipt) voucher',
            'SJ' => 'Stock journal', 'CM' => 'Commission voucher', 'CV' => 'Cash variance voucher', 'OB' => 'Opening balance voucher'];
        $i = 0;
        foreach ($vouchers as $code => $name) {
            DB::table('accounting_voucher_types')->insert(['id' => Str::uuid7()->toString(), 'code' => $code, 'name' => $name, 'sort_order' => ++$i]);
        }
    }

    public function down(): void
    {
        foreach (['accounting_party_payments', 'accounting_reconciliation_lines', 'accounting_reconciliations', 'accounting_bank_accounts', 'accounting_ledger_heads',
            'accounting_journal_entry_lines', 'accounting_journal_entries', 'accounting_parties', 'accounting_periods', 'accounting_account_roles',
            'accounting_chart_of_accounts', 'accounting_voucher_types', 'accounting_account_types'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table} CASCADE");
        }
    }
};
