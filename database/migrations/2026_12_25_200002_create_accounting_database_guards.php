<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Database-level accounting rules (PL/pgSQL only, valid on PostgreSQL 16 - 19). The application checks the same things with friendlier
// messages; these triggers are what stops a direct write, a bug, or a forgotten code path.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- ---------------------------------------------------------------------------------------------------------------- journal entries
CREATE OR REPLACE FUNCTION accounting_entry_insert_guard() RETURNS trigger AS $$
DECLARE p accounting_periods%ROWTYPE;
BEGIN
    IF NEW.status <> 'draft' THEN
        RAISE EXCEPTION 'Journal entries are created as drafts and posted afterwards.';
    END IF;
    SELECT * INTO p FROM accounting_periods WHERE company_id = NEW.company_id AND id = NEW.accounting_period_id;
    IF NEW.entry_date < p.starts_on OR NEW.entry_date > p.ends_on THEN
        RAISE EXCEPTION 'The entry date % is outside its accounting period (% to %).', NEW.entry_date, p.starts_on, p.ends_on;
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION accounting_entry_guard() RETURNS trigger AS $$
DECLARE
    line_count bigint; debits numeric; credits numeric;
    p accounting_periods%ROWTYPE;
    expected_seq bigint;
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status = 'posted' THEN
            RAISE EXCEPTION 'Posted journal entries cannot be deleted; reverse them instead.';
        END IF;
        RETURN OLD;
    END IF;

    IF OLD.status = 'posted' THEN
        -- Only the reversal bookkeeping of a posted entry may change, and only once.
        IF NEW.status <> 'posted'
            OR NEW.company_id IS DISTINCT FROM OLD.company_id OR NEW.branch_id IS DISTINCT FROM OLD.branch_id
            OR NEW.voucher_type_id IS DISTINCT FROM OLD.voucher_type_id OR NEW.voucher_number IS DISTINCT FROM OLD.voucher_number
            OR NEW.entry_date IS DISTINCT FROM OLD.entry_date OR NEW.accounting_period_id IS DISTINCT FROM OLD.accounting_period_id
            OR NEW.entry_kind IS DISTINCT FROM OLD.entry_kind OR NEW.reference IS DISTINCT FROM OLD.reference OR NEW.description IS DISTINCT FROM OLD.description
            OR NEW.source_type IS DISTINCT FROM OLD.source_type OR NEW.source_id IS DISTINCT FROM OLD.source_id OR NEW.source_event IS DISTINCT FROM OLD.source_event
            OR NEW.reversal_of_id IS DISTINCT FROM OLD.reversal_of_id OR NEW.created_by IS DISTINCT FROM OLD.created_by
            OR NEW.posted_by IS DISTINCT FROM OLD.posted_by OR NEW.posted_at IS DISTINCT FROM OLD.posted_at
            OR NEW.chain_seq IS DISTINCT FROM OLD.chain_seq OR NEW.previous_hash IS DISTINCT FROM OLD.previous_hash OR NEW.entry_hash IS DISTINCT FROM OLD.entry_hash
            OR (OLD.reversed_by_id IS NOT NULL AND NEW.reversed_by_id IS DISTINCT FROM OLD.reversed_by_id)
        THEN
            RAISE EXCEPTION 'Posted journal entries are immutable; reverse them instead.';
        END IF;
        RETURN NEW;
    END IF;

    -- draft: keep the original identity
    IF NEW.company_id IS DISTINCT FROM OLD.company_id THEN
        RAISE EXCEPTION 'An entry cannot move to another company.';
    END IF;

    IF NEW.entry_date IS DISTINCT FROM OLD.entry_date OR NEW.accounting_period_id IS DISTINCT FROM OLD.accounting_period_id THEN
        SELECT * INTO p FROM accounting_periods WHERE company_id = NEW.company_id AND id = NEW.accounting_period_id;
        IF NEW.entry_date < p.starts_on OR NEW.entry_date > p.ends_on THEN
            RAISE EXCEPTION 'The entry date % is outside its accounting period (% to %).', NEW.entry_date, p.starts_on, p.ends_on;
        END IF;
    END IF;

    IF NEW.status = 'posted' THEN
        SELECT * INTO p FROM accounting_periods WHERE company_id = NEW.company_id AND id = NEW.accounting_period_id;
        IF p.status <> 'open' THEN
            RAISE EXCEPTION 'The accounting period % is % : nothing can be posted in it.', p.name, p.status;
        END IF;
        IF NEW.entry_date < p.starts_on OR NEW.entry_date > p.ends_on THEN
            RAISE EXCEPTION 'The entry date % is outside its accounting period (% to %).', NEW.entry_date, p.starts_on, p.ends_on;
        END IF;

        SELECT COUNT(*), COALESCE(SUM(debit), 0), COALESCE(SUM(credit), 0) INTO line_count, debits, credits
        FROM accounting_journal_entry_lines WHERE journal_entry_id = NEW.id;
        IF line_count < 2 OR debits <> credits THEN
            RAISE EXCEPTION 'A journal entry can only be posted when it has at least two lines and its debits equal its credits (% lines, debit %, credit %).', line_count, debits, credits;
        END IF;

        IF EXISTS (SELECT 1 FROM accounting_journal_entry_lines l JOIN accounting_chart_of_accounts a ON a.id = l.account_id
                   WHERE l.journal_entry_id = NEW.id AND (a.is_group OR NOT a.is_active)) THEN
            RAISE EXCEPTION 'Journal lines can only post to active posting (non-group) accounts.';
        END IF;

        SELECT COALESCE(MAX(chain_seq), 0) + 1 INTO expected_seq FROM accounting_journal_entries WHERE company_id = NEW.company_id;
        IF NEW.chain_seq IS DISTINCT FROM expected_seq THEN
            RAISE EXCEPTION 'The ledger hash chain must continue at sequence % (got %).', expected_seq, NEW.chain_seq;
        END IF;

        -- the lines of a posted entry join the reports
        UPDATE accounting_journal_entry_lines SET is_posted = true WHERE journal_entry_id = NEW.id;
    ELSIF NEW.entry_date IS DISTINCT FROM OLD.entry_date THEN
        UPDATE accounting_journal_entry_lines SET entry_date = NEW.entry_date WHERE journal_entry_id = NEW.id;
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS accounting_entry_insert_guard ON accounting_journal_entries;
CREATE TRIGGER accounting_entry_insert_guard BEFORE INSERT ON accounting_journal_entries FOR EACH ROW EXECUTE FUNCTION accounting_entry_insert_guard();
DROP TRIGGER IF EXISTS accounting_entry_guard ON accounting_journal_entries;
CREATE TRIGGER accounting_entry_guard BEFORE UPDATE OR DELETE ON accounting_journal_entries FOR EACH ROW EXECUTE FUNCTION accounting_entry_guard();

-- ------------------------------------------------------------------------------------------------------------------------ lines
CREATE OR REPLACE FUNCTION accounting_line_guard() RETURNS trigger AS $$
DECLARE
    parent accounting_journal_entries%ROWTYPE;
    acct accounting_chart_of_accounts%ROWTYPE;
BEGIN
    SELECT * INTO parent FROM accounting_journal_entries
    WHERE id = CASE WHEN TG_OP = 'INSERT' THEN NEW.journal_entry_id ELSE OLD.journal_entry_id END;

    IF TG_OP = 'DELETE' THEN
        IF parent.status = 'posted' THEN
            RAISE EXCEPTION 'Posted journal entries are immutable; reverse them instead.';
        END IF;
        RETURN OLD;
    END IF;

    IF TG_OP = 'UPDATE' THEN
        IF NEW.is_posted IS DISTINCT FROM OLD.is_posted AND pg_trigger_depth() < 2 THEN
            RAISE EXCEPTION 'is_posted is maintained by the posting trigger only.';
        END IF;
        IF parent.status = 'posted' AND NOT (NEW.is_posted AND NOT OLD.is_posted AND pg_trigger_depth() >= 2) THEN
            RAISE EXCEPTION 'Posted journal entries are immutable; reverse them instead.';
        END IF;
        IF NEW.journal_entry_id IS DISTINCT FROM OLD.journal_entry_id OR NEW.company_id IS DISTINCT FROM OLD.company_id THEN
            RAISE EXCEPTION 'A journal line cannot move to another entry.';
        END IF;
    ELSE
        IF parent.status = 'posted' THEN
            RAISE EXCEPTION 'Posted journal entries are immutable; reverse them instead.';
        END IF;
        NEW.is_posted := false;
    END IF;

    IF TG_OP = 'INSERT' OR NEW.account_id IS DISTINCT FROM OLD.account_id THEN
        SELECT * INTO acct FROM accounting_chart_of_accounts WHERE company_id = NEW.company_id AND id = NEW.account_id;
        IF acct.is_group OR NOT acct.is_active THEN
            RAISE EXCEPTION 'Journal lines can only post to active posting (non-group) accounts (%).', acct.code;
        END IF;
    END IF;

    NEW.entry_date := parent.entry_date;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS accounting_line_guard ON accounting_journal_entry_lines;
CREATE TRIGGER accounting_line_guard BEFORE INSERT OR UPDATE OR DELETE ON accounting_journal_entry_lines FOR EACH ROW EXECUTE FUNCTION accounting_line_guard();

-- ------------------------------------------------------------------------------------------------------------------------ periods
CREATE OR REPLACE FUNCTION accounting_period_guard() RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status <> 'open' THEN
            RAISE EXCEPTION 'A closed or locked accounting period cannot be deleted.';
        END IF;
        RETURN OLD;
    END IF;

    IF TG_OP = 'UPDATE' THEN
        IF OLD.status = 'locked' THEN
            RAISE EXCEPTION 'A locked accounting period can never be changed.';
        END IF;
        IF (NEW.starts_on <> OLD.starts_on OR NEW.ends_on <> OLD.ends_on)
            AND EXISTS (SELECT 1 FROM accounting_journal_entries WHERE company_id = OLD.company_id AND accounting_period_id = OLD.id) THEN
            RAISE EXCEPTION 'The dates of a period with entries cannot change.';
        END IF;
        IF NEW.company_id <> OLD.company_id THEN
            RAISE EXCEPTION 'A period cannot move to another company.';
        END IF;
    END IF;

    IF EXISTS (SELECT 1 FROM accounting_periods WHERE company_id = NEW.company_id AND id <> NEW.id AND starts_on <= NEW.ends_on AND ends_on >= NEW.starts_on) THEN
        RAISE EXCEPTION 'Accounting periods of a company cannot overlap.';
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS accounting_period_guard ON accounting_periods;
CREATE TRIGGER accounting_period_guard BEFORE INSERT OR UPDATE OR DELETE ON accounting_periods FOR EACH ROW EXECUTE FUNCTION accounting_period_guard();

-- ------------------------------------------------------------------------------------------------------------------ chart of accounts
CREATE OR REPLACE FUNCTION accounting_coa_guard() RETURNS trigger AS $$
DECLARE
    t accounting_account_types%ROWTYPE;
    expected varchar(6);
BEGIN
    SELECT * INTO t FROM accounting_account_types WHERE id = NEW.account_type_id;
    expected := t.normal_balance;
    IF NEW.is_contra THEN
        expected := CASE WHEN t.normal_balance = 'debit' THEN 'credit' ELSE 'debit' END;
    END IF;
    IF NEW.normal_balance <> expected THEN
        RAISE EXCEPTION 'Account % : the normal balance does not match its type (contra accounts are the opposite).', NEW.code;
    END IF;

    IF TG_OP = 'UPDATE' THEN
        IF NEW.company_id IS DISTINCT FROM OLD.company_id THEN
            RAISE EXCEPTION 'An account cannot move to another company.';
        END IF;
        IF (NEW.account_type_id IS DISTINCT FROM OLD.account_type_id OR NEW.normal_balance IS DISTINCT FROM OLD.normal_balance OR NEW.is_group IS DISTINCT FROM OLD.is_group)
            AND EXISTS (SELECT 1 FROM accounting_journal_entry_lines WHERE company_id = OLD.company_id AND account_id = OLD.id) THEN
            RAISE EXCEPTION 'Account % has journal lines: its type, normal balance and group flag cannot change.', OLD.code;
        END IF;
        IF OLD.is_group AND NOT NEW.is_group AND EXISTS (SELECT 1 FROM accounting_chart_of_accounts WHERE company_id = OLD.company_id AND parent_id = OLD.id) THEN
            RAISE EXCEPTION 'A group account with child accounts cannot become a posting account.';
        END IF;
        IF NEW.account_type_id IS DISTINCT FROM OLD.account_type_id
            AND EXISTS (SELECT 1 FROM accounting_chart_of_accounts WHERE company_id = OLD.company_id AND parent_id = OLD.id AND account_type_id <> NEW.account_type_id) THEN
            RAISE EXCEPTION 'Child accounts must have the same type as their group.';
        END IF;
    END IF;

    IF NEW.parent_id IS NOT NULL THEN
        IF NOT EXISTS (SELECT 1 FROM accounting_chart_of_accounts p WHERE p.company_id = NEW.company_id AND p.id = NEW.parent_id AND p.is_group AND p.account_type_id = NEW.account_type_id) THEN
            RAISE EXCEPTION 'The parent account must be a group account of the same type and company.';
        END IF;
        IF TG_OP = 'UPDATE' AND NEW.parent_id IS DISTINCT FROM OLD.parent_id AND EXISTS (
            WITH RECURSIVE ancestors (id, parent_id) AS (
                SELECT id, parent_id FROM accounting_chart_of_accounts WHERE company_id = NEW.company_id AND id = NEW.parent_id
                UNION
                SELECT a.id, a.parent_id FROM accounting_chart_of_accounts a JOIN ancestors ON a.id = ancestors.parent_id AND a.company_id = NEW.company_id
            )
            SELECT 1 FROM ancestors WHERE id = NEW.id
        ) THEN
            RAISE EXCEPTION 'An account cannot be placed under itself or one of its own sub-accounts.';
        END IF;
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS accounting_coa_guard ON accounting_chart_of_accounts;
CREATE TRIGGER accounting_coa_guard BEFORE INSERT OR UPDATE ON accounting_chart_of_accounts FOR EACH ROW EXECUTE FUNCTION accounting_coa_guard();

-- Accounts with journal lines are never deleted (the FK already refuses it; this gives the reason in words).
CREATE OR REPLACE FUNCTION accounting_coa_delete_guard() RETURNS trigger AS $$
BEGIN
    IF OLD.is_system THEN
        RAISE EXCEPTION 'System account % cannot be deleted.', OLD.code;
    END IF;
    RETURN OLD;
END;
$$ LANGUAGE plpgsql;
DROP TRIGGER IF EXISTS accounting_coa_delete_guard ON accounting_chart_of_accounts;
CREATE TRIGGER accounting_coa_delete_guard BEFORE DELETE ON accounting_chart_of_accounts FOR EACH ROW EXECUTE FUNCTION accounting_coa_delete_guard();

-- Reference data is read-only for the application role at runtime.
CREATE OR REPLACE FUNCTION accounting_reference_guard() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'Account types and voucher types are fixed reference data.';
END;
$$ LANGUAGE plpgsql;
DROP TRIGGER IF EXISTS accounting_account_types_guard ON accounting_account_types;
CREATE TRIGGER accounting_account_types_guard BEFORE UPDATE OR DELETE ON accounting_account_types FOR EACH ROW EXECUTE FUNCTION accounting_reference_guard();
DROP TRIGGER IF EXISTS accounting_voucher_types_guard ON accounting_voucher_types;
CREATE TRIGGER accounting_voucher_types_guard BEFORE UPDATE OR DELETE ON accounting_voucher_types FOR EACH ROW EXECUTE FUNCTION accounting_reference_guard();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS accounting_voucher_types_guard ON accounting_voucher_types;
DROP TRIGGER IF EXISTS accounting_account_types_guard ON accounting_account_types;
DROP TRIGGER IF EXISTS accounting_coa_delete_guard ON accounting_chart_of_accounts;
DROP TRIGGER IF EXISTS accounting_coa_guard ON accounting_chart_of_accounts;
DROP TRIGGER IF EXISTS accounting_period_guard ON accounting_periods;
DROP TRIGGER IF EXISTS accounting_line_guard ON accounting_journal_entry_lines;
DROP TRIGGER IF EXISTS accounting_entry_guard ON accounting_journal_entries;
DROP TRIGGER IF EXISTS accounting_entry_insert_guard ON accounting_journal_entries;
DROP FUNCTION IF EXISTS accounting_reference_guard();
DROP FUNCTION IF EXISTS accounting_coa_delete_guard();
DROP FUNCTION IF EXISTS accounting_coa_guard();
DROP FUNCTION IF EXISTS accounting_period_guard();
DROP FUNCTION IF EXISTS accounting_line_guard();
DROP FUNCTION IF EXISTS accounting_entry_guard();
DROP FUNCTION IF EXISTS accounting_entry_insert_guard();
SQL);
    }
};
