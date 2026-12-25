-- Rules that live in triggers: the MariaDB twin of the plpgsql triggers in the migrations (accounting guards, append-only tables,
-- review resets) plus what MariaDB cannot declare: overlapping reference ranges, birth dates in the future, partial SET NULL.
-- Reading the period with a shared lock makes closing it wait for postings that have begun (PostgreSQL's foreign keys do that by themselves).
-- Written by hand; `php artisan db:mariadb-schema` puts it at the end of mariadb-schema.sql. Change a trigger here and in a migration.
-- @@
CREATE TRIGGER audit_logs_no_change_update BEFORE UPDATE ON audit_logs FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only (UPDATE blocked)';
END
-- @@
CREATE TRIGGER audit_logs_no_change_delete BEFORE DELETE ON audit_logs FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only (DELETE blocked)';
END
-- @@
CREATE TRIGGER clinical_signoffs_immutable_update BEFORE UPDATE ON clinical_signoffs FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'clinical_signoffs is append-only (UPDATE blocked)';
END
-- @@
CREATE TRIGGER clinical_signoffs_immutable_delete BEFORE DELETE ON clinical_signoffs FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'clinical_signoffs is append-only (DELETE blocked)';
END
-- @@
CREATE TRIGGER coupon_redemptions_immutable_update BEFORE UPDATE ON coupon_redemptions FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'coupon_redemptions is append-only (UPDATE blocked)';
END
-- @@
CREATE TRIGGER coupon_redemptions_immutable_delete BEFORE DELETE ON coupon_redemptions FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'coupon_redemptions is append-only (DELETE blocked)';
END
-- @@
CREATE TRIGGER critical_notifications_immutable_update BEFORE UPDATE ON critical_notifications FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'critical_notifications is append-only (UPDATE blocked)';
END
-- @@
CREATE TRIGGER critical_notifications_immutable_delete BEFORE DELETE ON critical_notifications FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'critical_notifications is append-only (DELETE blocked)';
END
-- @@
CREATE TRIGGER narrative_result_amendments_immutable_update BEFORE UPDATE ON narrative_result_amendments FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'narrative_result_amendments is append-only (UPDATE blocked)';
END
-- @@
CREATE TRIGGER narrative_result_amendments_immutable_delete BEFORE DELETE ON narrative_result_amendments FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'narrative_result_amendments is append-only (DELETE blocked)';
END
-- @@
CREATE TRIGGER appointment_status_history_immutable_update BEFORE UPDATE ON appointment_status_history FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'appointment_status_history is append-only (UPDATE blocked)';
END
-- @@
CREATE TRIGGER appointment_status_history_immutable_delete BEFORE DELETE ON appointment_status_history FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'appointment_status_history is append-only (DELETE blocked)';
END
-- @@
CREATE TRIGGER report_signers_immutable_update BEFORE UPDATE ON report_signers FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'report_signers is append-only (UPDATE blocked)';
END
-- @@
CREATE TRIGGER accounting_account_types_guard_update BEFORE UPDATE ON accounting_account_types FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Account types and voucher types are fixed reference data.';
END
-- @@
CREATE TRIGGER accounting_account_types_guard_delete BEFORE DELETE ON accounting_account_types FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Account types and voucher types are fixed reference data.';
END
-- @@
CREATE TRIGGER accounting_voucher_types_guard_update BEFORE UPDATE ON accounting_voucher_types FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Account types and voucher types are fixed reference data.';
END
-- @@
CREATE TRIGGER accounting_voucher_types_guard_delete BEFORE DELETE ON accounting_voucher_types FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Account types and voucher types are fixed reference data.';
END
-- @@
CREATE TRIGGER accounting_coa_delete_guard BEFORE DELETE ON accounting_chart_of_accounts FOR EACH ROW
BEGIN
    IF OLD.is_system THEN
        SET @lab_msg = CONCAT('System account ', OLD.code, ' cannot be deleted.'); SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = @lab_msg;
    END IF;
END
-- @@
CREATE TRIGGER accounting_coa_guard_insert BEFORE INSERT ON accounting_chart_of_accounts FOR EACH ROW
BEGIN
    DECLARE type_balance varchar(6);
    SELECT normal_balance INTO type_balance FROM accounting_account_types WHERE id = NEW.account_type_id;
    IF NEW.normal_balance <> IF(NEW.is_contra, IF(type_balance = 'debit', 'credit', 'debit'), type_balance) THEN
        SET @lab_msg = CONCAT('Account ', NEW.code, ' : the normal balance does not match its type (contra accounts are the opposite).'); SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = @lab_msg;
    END IF;
    IF NEW.parent_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM accounting_chart_of_accounts p WHERE p.company_id = NEW.company_id AND p.id = NEW.parent_id AND p.is_group AND p.account_type_id = NEW.account_type_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The parent account must be a group account of the same type and company.';
    END IF;
END
-- @@
CREATE TRIGGER accounting_coa_guard_update BEFORE UPDATE ON accounting_chart_of_accounts FOR EACH ROW
BEGIN
    DECLARE type_balance varchar(6);
    SELECT normal_balance INTO type_balance FROM accounting_account_types WHERE id = NEW.account_type_id;
    IF NEW.normal_balance <> IF(NEW.is_contra, IF(type_balance = 'debit', 'credit', 'debit'), type_balance) THEN
        SET @lab_msg = CONCAT('Account ', NEW.code, ' : the normal balance does not match its type (contra accounts are the opposite).'); SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = @lab_msg;
    END IF;
    IF NOT (NEW.company_id <=> OLD.company_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An account cannot move to another company.';
    END IF;
    IF (NEW.account_type_id <> OLD.account_type_id OR NEW.normal_balance <> OLD.normal_balance OR NEW.is_group <> OLD.is_group)
        AND EXISTS (SELECT 1 FROM accounting_journal_entry_lines WHERE company_id = OLD.company_id AND account_id = OLD.id) THEN
        SET @lab_msg = CONCAT('Account ', OLD.code, ' has journal lines: its type, normal balance and group flag cannot change.'); SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = @lab_msg;
    END IF;
    IF OLD.is_group AND NOT NEW.is_group AND EXISTS (SELECT 1 FROM accounting_chart_of_accounts WHERE company_id = OLD.company_id AND parent_id = OLD.id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A group account with child accounts cannot become a posting account.';
    END IF;
    IF NEW.account_type_id <> OLD.account_type_id
        AND EXISTS (SELECT 1 FROM accounting_chart_of_accounts WHERE company_id = OLD.company_id AND parent_id = OLD.id AND account_type_id <> NEW.account_type_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Child accounts must have the same type as their group.';
    END IF;
    IF NEW.parent_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM accounting_chart_of_accounts p WHERE p.company_id = NEW.company_id AND p.id = NEW.parent_id AND p.is_group AND p.account_type_id = NEW.account_type_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The parent account must be a group account of the same type and company.';
    END IF;
    IF NEW.parent_id IS NOT NULL AND NOT (NEW.parent_id <=> OLD.parent_id) AND EXISTS (
        WITH RECURSIVE ancestors (id, parent_id) AS (
            SELECT id, parent_id FROM accounting_chart_of_accounts WHERE company_id = NEW.company_id AND id = NEW.parent_id
            UNION
            SELECT a.id, a.parent_id FROM accounting_chart_of_accounts a JOIN ancestors ON a.id = ancestors.parent_id AND a.company_id = NEW.company_id
        )
        SELECT 1 FROM ancestors WHERE id = NEW.id
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An account cannot be placed under itself or one of its own sub-accounts.';
    END IF;
END
-- @@
CREATE TRIGGER accounting_entry_insert_guard BEFORE INSERT ON accounting_journal_entries FOR EACH ROW
BEGIN
    DECLARE p_from, p_to date;
    IF NEW.status <> 'draft' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Journal entries are created as drafts and posted afterwards.';
    END IF;
    SELECT starts_on, ends_on INTO p_from, p_to FROM accounting_periods WHERE company_id = NEW.company_id AND id = NEW.accounting_period_id LOCK IN SHARE MODE;
    IF NEW.entry_date < p_from OR NEW.entry_date > p_to THEN
        SET @lab_msg = CONCAT('The entry date ', NEW.entry_date, ' is outside its accounting period (', p_from, ' to ', p_to, ').'); SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = @lab_msg;
    END IF;
END
-- @@
CREATE TRIGGER accounting_entry_guard_delete BEFORE DELETE ON accounting_journal_entries FOR EACH ROW
BEGIN
    IF OLD.status = 'posted' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal entries cannot be deleted; reverse them instead.';
    END IF;
END
-- @@
CREATE TRIGGER accounting_entry_guard_update BEFORE UPDATE ON accounting_journal_entries FOR EACH ROW
BEGIN
    DECLARE p_from, p_to date;
    DECLARE p_name, p_status varchar(255);
    DECLARE line_count, expected_seq bigint;
    DECLARE debits, credits decimal(20,4);
    IF OLD.status = 'posted' THEN
        -- Only the reversal bookkeeping of a posted entry may change, and only once.
        IF NEW.status <> 'posted'
        OR NOT (NEW.`company_id` <=> OLD.`company_id`)
        OR NOT (NEW.`branch_id` <=> OLD.`branch_id`)
        OR NOT (NEW.`voucher_type_id` <=> OLD.`voucher_type_id`)
        OR NOT (NEW.`voucher_number` <=> OLD.`voucher_number`)
        OR NOT (NEW.`entry_date` <=> OLD.`entry_date`)
        OR NOT (NEW.`accounting_period_id` <=> OLD.`accounting_period_id`)
        OR NOT (NEW.`entry_kind` <=> OLD.`entry_kind`)
        OR NOT (NEW.`reference` <=> OLD.`reference`)
        OR NOT (NEW.`description` <=> OLD.`description`)
        OR NOT (NEW.`source_type` <=> OLD.`source_type`)
        OR NOT (NEW.`source_id` <=> OLD.`source_id`)
        OR NOT (NEW.`source_event` <=> OLD.`source_event`)
        OR NOT (NEW.`reversal_of_id` <=> OLD.`reversal_of_id`)
        OR NOT (NEW.`created_by` <=> OLD.`created_by`)
        OR NOT (NEW.`posted_by` <=> OLD.`posted_by`)
        OR NOT (NEW.`posted_at` <=> OLD.`posted_at`)
        OR NOT (NEW.`chain_seq` <=> OLD.`chain_seq`)
        OR NOT (NEW.`previous_hash` <=> OLD.`previous_hash`)
        OR NOT (NEW.`entry_hash` <=> OLD.`entry_hash`)
        OR (OLD.reversed_by_id IS NOT NULL AND NOT (NEW.reversed_by_id <=> OLD.reversed_by_id)) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal entries are immutable; reverse them instead.';
        END IF;
    ELSE
        IF NOT (NEW.company_id <=> OLD.company_id) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An entry cannot move to another company.';
        END IF;
        SELECT name, status INTO p_name, p_status FROM accounting_periods WHERE company_id = NEW.company_id AND id = NEW.accounting_period_id;
        IF NEW.status = 'posted' AND p_status <> 'open' THEN
            SET @lab_msg = CONCAT('The accounting period ', p_name, ' is ', p_status, ' : nothing can be posted in it.'); SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = @lab_msg;
        END IF;
        SELECT starts_on, ends_on INTO p_from, p_to FROM accounting_periods WHERE company_id = NEW.company_id AND id = NEW.accounting_period_id;
        IF NEW.entry_date < p_from OR NEW.entry_date > p_to THEN
            SET @lab_msg = CONCAT('The entry date ', NEW.entry_date, ' is outside its accounting period (', p_from, ' to ', p_to, ').'); SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = @lab_msg;
        END IF;
        IF NEW.status = 'posted' THEN
            SELECT COUNT(*), COALESCE(SUM(debit), 0), COALESCE(SUM(credit), 0) INTO line_count, debits, credits FROM accounting_journal_entry_lines WHERE journal_entry_id = NEW.id;
            IF line_count < 2 OR debits <> credits THEN
                SET @lab_msg = CONCAT('A journal entry can only be posted when it has at least two lines and its debits equal its credits (', line_count, ' lines, debit ', debits, ', credit ', credits, ').'); SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = @lab_msg;
            END IF;
            IF EXISTS (SELECT 1 FROM accounting_journal_entry_lines l JOIN accounting_chart_of_accounts a ON a.id = l.account_id WHERE l.journal_entry_id = NEW.id AND (a.is_group OR NOT a.is_active)) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Journal lines can only post to active posting (non-group) accounts.';
            END IF;
            SELECT COALESCE(MAX(chain_seq), 0) + 1 INTO expected_seq FROM accounting_journal_entries WHERE company_id = NEW.company_id;
            IF NOT (NEW.chain_seq <=> expected_seq) THEN
                SET @lab_msg = CONCAT('The ledger hash chain must continue at sequence ', expected_seq, ' (got ', COALESCE(NEW.chain_seq, 'NULL'), ').'); SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = @lab_msg;
            END IF;
        END IF;
    END IF;
END
-- @@
CREATE TRIGGER accounting_entry_lines_follow AFTER UPDATE ON accounting_journal_entries FOR EACH ROW
BEGIN
    -- the lines of a posted entry join the reports, and lines carry the date of their entry
    IF OLD.status = 'draft' AND NEW.status = 'posted' THEN
        UPDATE accounting_journal_entry_lines SET is_posted = 1 WHERE journal_entry_id = NEW.id;
    ELSEIF OLD.status = 'draft' AND NEW.entry_date <> OLD.entry_date THEN
        UPDATE accounting_journal_entry_lines SET entry_date = NEW.entry_date WHERE journal_entry_id = NEW.id;
    END IF;
END
-- @@
CREATE TRIGGER accounting_line_guard_insert BEFORE INSERT ON accounting_journal_entry_lines FOR EACH ROW
BEGIN
    DECLARE e_status, a_code varchar(255);
    DECLARE a_ok tinyint DEFAULT 1;
    DECLARE e_date date;
    SELECT status, entry_date INTO e_status, e_date FROM accounting_journal_entries WHERE id = NEW.journal_entry_id;
    IF e_status = 'posted' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal entries are immutable; reverse them instead.';
    END IF;
    SELECT code, is_active AND NOT is_group INTO a_code, a_ok FROM accounting_chart_of_accounts WHERE company_id = NEW.company_id AND id = NEW.account_id;
    IF NOT a_ok THEN
        SET @lab_msg = CONCAT('Journal lines can only post to active posting (non-group) accounts (', a_code, ').'); SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = @lab_msg;
    END IF;
    SET NEW.is_posted = 0, NEW.entry_date = COALESCE(e_date, NEW.entry_date);
END
-- @@
CREATE TRIGGER accounting_line_guard_update BEFORE UPDATE ON accounting_journal_entry_lines FOR EACH ROW
BEGIN
    DECLARE e_status, a_code varchar(255);
    DECLARE a_ok tinyint DEFAULT 1;
    DECLARE e_date date;
    DECLARE by_posting tinyint DEFAULT 0;
    SELECT status, entry_date INTO e_status, e_date FROM accounting_journal_entries WHERE id = OLD.journal_entry_id;
    -- an entry is posted before its lines: only accounting_entry_lines_follow meets a posted entry with lines that are not
    SET by_posting = COALESCE(e_status = 'posted', 0);
    IF NEW.is_posted <> OLD.is_posted AND NOT (by_posting AND NEW.is_posted) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'is_posted is maintained by the posting trigger only.';
    END IF;
    IF e_status = 'posted' AND NOT (NEW.is_posted AND NOT OLD.is_posted AND by_posting) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal entries are immutable; reverse them instead.';
    END IF;
    IF NEW.journal_entry_id <> OLD.journal_entry_id OR NEW.company_id <> OLD.company_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A journal line cannot move to another entry.';
    END IF;
    IF NEW.account_id <> OLD.account_id THEN
        SELECT code, is_active AND NOT is_group INTO a_code, a_ok FROM accounting_chart_of_accounts WHERE company_id = NEW.company_id AND id = NEW.account_id;
        IF NOT a_ok THEN
            SET @lab_msg = CONCAT('Journal lines can only post to active posting (non-group) accounts (', a_code, ').'); SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = @lab_msg;
        END IF;
    END IF;
    SET NEW.entry_date = e_date;
END
-- @@
CREATE TRIGGER accounting_line_guard_delete BEFORE DELETE ON accounting_journal_entry_lines FOR EACH ROW
BEGIN
    IF EXISTS (SELECT 1 FROM accounting_journal_entries WHERE id = OLD.journal_entry_id AND status = 'posted') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal entries are immutable; reverse them instead.';
    END IF;
END
-- @@
CREATE TRIGGER accounting_period_guard_insert BEFORE INSERT ON accounting_periods FOR EACH ROW
BEGIN
    IF EXISTS (SELECT 1 FROM accounting_periods WHERE company_id = NEW.company_id AND id <> NEW.id AND starts_on <= NEW.ends_on AND ends_on >= NEW.starts_on) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Accounting periods of a company cannot overlap.';
    END IF;
END
-- @@
CREATE TRIGGER accounting_period_guard_delete BEFORE DELETE ON accounting_periods FOR EACH ROW
BEGIN
    IF OLD.status <> 'open' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A closed or locked accounting period cannot be deleted.';
    END IF;
END
-- @@
CREATE TRIGGER accounting_period_guard_update BEFORE UPDATE ON accounting_periods FOR EACH ROW
BEGIN
    IF OLD.status = 'locked' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A locked accounting period can never be changed.';
    END IF;
    IF (NEW.starts_on <> OLD.starts_on OR NEW.ends_on <> OLD.ends_on)
        AND EXISTS (SELECT 1 FROM accounting_journal_entries WHERE company_id = OLD.company_id AND accounting_period_id = OLD.id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The dates of a period with entries cannot change.';
    END IF;
    IF NEW.company_id <> OLD.company_id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A period cannot move to another company.';
    END IF;
    IF EXISTS (SELECT 1 FROM accounting_periods WHERE company_id = NEW.company_id AND id <> NEW.id AND starts_on <= NEW.ends_on AND ends_on >= NEW.starts_on) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Accounting periods of a company cannot overlap.';
    END IF;
END
-- @@
CREATE TRIGGER narrative_results_freeze_trg BEFORE UPDATE ON narrative_results FOR EACH ROW
BEGIN
    IF OLD.status IN ('approved', 'amended') AND NEW.status <> 'amended'
        AND (NOT (NEW.`sections` <=> OLD.`sections`)
        OR NOT (NEW.`impression` <=> OLD.`impression`)
        OR NOT (NEW.`recommendation` <=> OLD.`recommendation`)) THEN
        SET @lab_msg = CONCAT('released narrative report ', OLD.id, ' can only be changed through an amendment'); SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = @lab_msg;
    END IF;
END
-- @@
CREATE TRIGGER narrative_sections_reset_review_insert AFTER INSERT ON narrative_template_sections FOR EACH ROW
BEGIN
    UPDATE narrative_templates SET review_status = 'needs_review', reviewed_by = NULL, reviewed_at = NULL, updated_at = current_timestamp(6)
    WHERE id = NEW.template_id AND review_status = 'reviewed' AND reviewed_by IS NOT NULL;
END
-- @@
CREATE TRIGGER narrative_sections_reset_review_update AFTER UPDATE ON narrative_template_sections FOR EACH ROW
BEGIN
    UPDATE narrative_templates SET review_status = 'needs_review', reviewed_by = NULL, reviewed_at = NULL, updated_at = current_timestamp(6)
    WHERE id = NEW.template_id AND review_status = 'reviewed' AND reviewed_by IS NOT NULL;
END
-- @@
CREATE TRIGGER narrative_sections_reset_review_delete AFTER DELETE ON narrative_template_sections FOR EACH ROW
BEGIN
    UPDATE narrative_templates SET review_status = 'needs_review', reviewed_by = NULL, reviewed_at = NULL, updated_at = current_timestamp(6)
    WHERE id = OLD.template_id AND review_status = 'reviewed' AND reviewed_by IS NOT NULL;
END
-- @@
CREATE TRIGGER narrative_templates_reset_review BEFORE UPDATE ON narrative_templates FOR EACH ROW
BEGIN
    IF OLD.review_status = 'reviewed' AND OLD.reviewed_by IS NOT NULL AND NEW.reviewed_at <=> OLD.reviewed_at
        AND (NOT (NEW.`name` <=> OLD.`name`)
        OR NOT (NEW.`description` <=> OLD.`description`)
        OR NOT (NEW.`impression_default` <=> OLD.`impression_default`)
        OR NOT (NEW.`recommendation_default` <=> OLD.`recommendation_default`)
        OR NOT (NEW.`language` <=> OLD.`language`)
        OR NOT (NEW.`modality` <=> OLD.`modality`)) THEN
        SET NEW.review_status = 'needs_review', NEW.reviewed_by = NULL, NEW.reviewed_at = NULL;
    END IF;
END
-- @@
CREATE TRIGGER reference_ranges_no_overlap_insert BEFORE INSERT ON reference_ranges FOR EACH ROW
BEGIN
    IF NEW.deleted_at IS NULL AND EXISTS (SELECT 1 FROM reference_ranges r WHERE r.parameter_id = NEW.parameter_id AND r.id <> NEW.id AND r.deleted_at IS NULL AND r.sex = NEW.sex AND r.context = NEW.context
        AND r.age_min_days < COALESCE(NEW.age_max_days, 2147483647) AND NEW.age_min_days < COALESCE(r.age_max_days, 2147483647)
        AND (NEW.effective_to IS NULL OR r.effective_from < NEW.effective_to) AND (r.effective_to IS NULL OR NEW.effective_from < r.effective_to)) THEN
        SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = 'conflicting key value violates exclusion constraint "reference_ranges_no_overlap"';
    END IF;
END
-- @@
CREATE TRIGGER reference_ranges_reset_verified BEFORE UPDATE ON reference_ranges FOR EACH ROW
BEGIN
    IF (OLD.verified_from_primary_source OR NOT (OLD.`condition` <=> 'needs_review')) AND NEW.reviewed_at <=> OLD.reviewed_at
        AND (NOT (NEW.`sex` <=> OLD.`sex`)
        OR NOT (NEW.`age_min_days` <=> OLD.`age_min_days`)
        OR NOT (NEW.`age_max_days` <=> OLD.`age_max_days`)
        OR NOT (NEW.`low` <=> OLD.`low`)
        OR NOT (NEW.`high` <=> OLD.`high`)
        OR NOT (NEW.`critical_low` <=> OLD.`critical_low`)
        OR NOT (NEW.`critical_high` <=> OLD.`critical_high`)
        OR NOT (NEW.`text_range` <=> OLD.`text_range`)
        OR NOT (NEW.`method_id` <=> OLD.`method_id`)
        OR NOT (NEW.`context` <=> OLD.`context`)
        OR NOT (NEW.`effective_from` <=> OLD.`effective_from`)
        OR NOT (NEW.`effective_to` <=> OLD.`effective_to`)) THEN
        SET NEW.verified_from_primary_source = 0, NEW.`condition` = 'needs_review', NEW.reviewed_by = NULL, NEW.reviewed_at = NULL;
    END IF;
    IF NEW.deleted_at IS NULL AND EXISTS (SELECT 1 FROM reference_ranges r WHERE r.parameter_id = NEW.parameter_id AND r.id <> NEW.id AND r.deleted_at IS NULL AND r.sex = NEW.sex AND r.context = NEW.context
        AND r.age_min_days < COALESCE(NEW.age_max_days, 2147483647) AND NEW.age_min_days < COALESCE(r.age_max_days, 2147483647)
        AND (NEW.effective_to IS NULL OR r.effective_from < NEW.effective_to) AND (r.effective_to IS NULL OR NEW.effective_from < r.effective_to)) THEN
        SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = 'conflicting key value violates exclusion constraint "reference_ranges_no_overlap"';
    END IF;
END
-- @@
CREATE TRIGGER test_parameters_reset_verified_ranges AFTER UPDATE ON test_parameters FOR EACH ROW
BEGIN
    IF NOT (NEW.unit_id <=> OLD.unit_id) THEN
        UPDATE reference_ranges SET verified_from_primary_source = 0, `condition` = 'needs_review', reviewed_by = NULL, reviewed_at = NULL, updated_at = current_timestamp(6)
        WHERE parameter_id = NEW.id AND verified_from_primary_source;
    END IF;
END
-- @@
CREATE TRIGGER patients_dob_check_insert BEFORE INSERT ON patients FOR EACH ROW
BEGIN
    IF NEW.dob > current_date + INTERVAL 1 DAY THEN
        SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = 'new row for relation "patients" violates check constraint "patients_dob_check"';
    END IF;
END
-- @@
CREATE TRIGGER patients_dob_check_update BEFORE UPDATE ON patients FOR EACH ROW
BEGIN
    IF NEW.dob > current_date + INTERVAL 1 DAY THEN
        SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = 'new row for relation "patients" violates check constraint "patients_dob_check"';
    END IF;
END
-- @@
CREATE TRIGGER analyzer_messages_detach BEFORE DELETE ON analyzer_messages FOR EACH ROW
BEGIN
    UPDATE analyzer_images SET analyzer_message_id = NULL WHERE company_id = OLD.company_id AND analyzer_message_id = OLD.id;
    UPDATE result_conflicts SET analyzer_message_id = NULL WHERE company_id = OLD.company_id AND analyzer_message_id = OLD.id;
END
