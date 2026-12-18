<?php

use App\Support\Rbac\DefaultRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// "Money in / Money out" (simple mode over the double-entry books). One row per thing a non-accountant recorded: the journal entry (or supplier /
// client payment) it created is linked, so the screen can show it in plain words and undo it. Tenant composite FKs like every other table.
// Also: a cashier shift now knows the cash that left or entered its drawer outside invoices (expenses, top-ups, supplier / referrer payments),
// otherwise the shift's expected cash would not match the books and a false "cash short" would be posted on close.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE finance_entries (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    entry_no varchar(30) NOT NULL,
    kind varchar(20) NOT NULL CHECK (kind IN ('expense','income','supplier_payment','client_receipt','drawer_topup','drawer_withdrawal','cash_to_bank','bank_to_cash')),
    category varchar(30),
    amount numeric(14,2) NOT NULL CHECK (amount > 0),
    entry_date date NOT NULL,
    method varchar(6) NOT NULL CHECK (method IN ('cash','bank','wallet')),
    bank_account_id uuid,
    supplier_id uuid,
    corporate_client_id uuid,
    reference varchar(100),
    note varchar(500),
    status varchar(8) NOT NULL DEFAULT 'posted' CHECK (status IN ('pending','posted','rejected','reversed')),
    shift_id uuid,
    journal_entry_id uuid,
    reversal_entry_id uuid,
    party_payment_id uuid,
    created_by uuid NOT NULL,
    approved_by uuid, approved_at timestamptz, decision_note varchar(255),
    reversed_by uuid, reversed_at timestamptz, reverse_reason varchar(255),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    UNIQUE (company_id, branch_id, entry_no),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, bank_account_id) REFERENCES accounting_bank_accounts (company_id, id),
    FOREIGN KEY (company_id, supplier_id) REFERENCES suppliers (company_id, id),
    FOREIGN KEY (company_id, corporate_client_id) REFERENCES corporate_clients (company_id, id),
    FOREIGN KEY (company_id, shift_id) REFERENCES cashier_shifts (company_id, id),
    FOREIGN KEY (company_id, journal_entry_id) REFERENCES accounting_journal_entries (company_id, id),
    FOREIGN KEY (company_id, reversal_entry_id) REFERENCES accounting_journal_entries (company_id, id),
    FOREIGN KEY (company_id, party_payment_id) REFERENCES accounting_party_payments (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, approved_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, reversed_by) REFERENCES users (company_id, id),
    CHECK ((status = 'reversed') = (reversed_at IS NOT NULL)),
    CHECK (kind NOT IN ('supplier_payment') OR supplier_id IS NOT NULL),
    CHECK (kind NOT IN ('client_receipt') OR corporate_client_id IS NOT NULL)
);
CREATE INDEX finance_entries_list_idx ON finance_entries (company_id, branch_id, entry_date DESC, created_at DESC);
CREATE INDEX finance_entries_status_idx ON finance_entries (company_id, status) WHERE status = 'pending';
CREATE INDEX finance_entries_creator_idx ON finance_entries (created_by);
CREATE INDEX finance_entries_shift_idx ON finance_entries (company_id, shift_id) WHERE shift_id IS NOT NULL;
CREATE INDEX finance_entries_bank_idx ON finance_entries (company_id, bank_account_id) WHERE bank_account_id IS NOT NULL;
CREATE INDEX finance_entries_supplier_idx ON finance_entries (company_id, supplier_id) WHERE supplier_id IS NOT NULL;
CREATE INDEX finance_entries_client_idx ON finance_entries (company_id, corporate_client_id) WHERE corporate_client_id IS NOT NULL;
CREATE INDEX finance_entries_je_idx ON finance_entries (company_id, journal_entry_id) WHERE journal_entry_id IS NOT NULL;
CREATE INDEX finance_entries_rev_idx ON finance_entries (company_id, reversal_entry_id) WHERE reversal_entry_id IS NOT NULL;
CREATE INDEX finance_entries_pp_idx ON finance_entries (company_id, party_payment_id) WHERE party_payment_id IS NOT NULL;
CREATE INDEX finance_entries_approver_idx ON finance_entries (approved_by) WHERE approved_by IS NOT NULL;
CREATE INDEX finance_entries_reverser_idx ON finance_entries (reversed_by) WHERE reversed_by IS NOT NULL;

-- invoice receipts created by one "Receive from corporate client" (so the undo can void exactly those)
CREATE TABLE finance_entry_payments (
    company_id uuid NOT NULL,
    finance_entry_id uuid NOT NULL,
    payment_id uuid NOT NULL,
    PRIMARY KEY (finance_entry_id, payment_id),
    FOREIGN KEY (company_id, finance_entry_id) REFERENCES finance_entries (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, payment_id) REFERENCES payments (company_id, id)
);
CREATE INDEX finance_entry_payments_payment_idx ON finance_entry_payments (company_id, payment_id);

ALTER TABLE commission_payouts ADD COLUMN shift_id uuid;
ALTER TABLE commission_payouts ADD FOREIGN KEY (company_id, shift_id) REFERENCES cashier_shifts (company_id, id);
CREATE INDEX commission_payouts_shift_idx ON commission_payouts (company_id, shift_id) WHERE shift_id IS NOT NULL;
ALTER TABLE accounting_party_payments ADD COLUMN shift_id uuid;
ALTER TABLE accounting_party_payments ADD FOREIGN KEY (company_id, shift_id) REFERENCES cashier_shifts (company_id, id);
CREATE INDEX accounting_pp_shift_idx ON accounting_party_payments (company_id, shift_id) WHERE shift_id IS NOT NULL;
SQL);

        DefaultRoles::upgradeExisting(null, createMissing: false);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE accounting_party_payments DROP COLUMN IF EXISTS shift_id; ALTER TABLE commission_payouts DROP COLUMN IF EXISTS shift_id; DROP TABLE IF EXISTS finance_entry_payments CASCADE; DROP TABLE IF EXISTS finance_entries CASCADE;');
    }
};
