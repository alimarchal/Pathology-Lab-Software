<?php

use App\Support\Rbac\DefaultRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Referring-doctor portal: a doctor / clinic that already exists in `referrers` gets its own login (an ordinary users row with account_type = 'referrer'
// and the "Referring Doctor" role), sees ONLY the orders that name it as referrer, and downloads released reports unless the patient or the company said no.
// Temporary credentials are issued by staff and shown once (nothing recoverable is stored); one active session per doctor; own lockout on top of the shared throttle.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE users DROP CONSTRAINT IF EXISTS users_account_type_check;
ALTER TABLE users ALTER COLUMN account_type TYPE varchar(10);
ALTER TABLE users ADD CONSTRAINT users_account_type_check CHECK (account_type IN ('staff','patient','referrer'));
CREATE INDEX users_referrer_account_idx ON users (company_id) WHERE account_type = 'referrer' AND deleted_at IS NULL;

CREATE TABLE referrer_portal_accounts (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    referrer_id uuid NOT NULL,
    user_id uuid NOT NULL,
    must_change_password boolean NOT NULL DEFAULT true,
    temp_password_expires_at timestamptz,
    is_active boolean NOT NULL DEFAULT true,
    notify_email boolean NOT NULL DEFAULT true,
    failed_logins smallint NOT NULL DEFAULT 0 CHECK (failed_logins >= 0),
    locked_until timestamptz,
    last_login_at timestamptz,
    session_hash char(64),
    session_started_at timestamptz,
    session_seen_at timestamptz,
    created_by uuid,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, referrer_id) REFERENCES referrers (company_id, id),
    FOREIGN KEY (company_id, user_id) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    CHECK (NOT must_change_password OR temp_password_expires_at IS NOT NULL),
    CHECK ((session_hash IS NULL) = (session_seen_at IS NULL))
);
CREATE UNIQUE INDEX referrer_portal_accounts_referrer_uq ON referrer_portal_accounts (referrer_id) WHERE deleted_at IS NULL;
CREATE UNIQUE INDEX referrer_portal_accounts_user_uq ON referrer_portal_accounts (user_id) WHERE deleted_at IS NULL;
CREATE INDEX referrer_portal_accounts_company_referrer_idx ON referrer_portal_accounts (company_id, referrer_id);
CREATE INDEX referrer_portal_accounts_company_user_idx ON referrer_portal_accounts (company_id, user_id);
CREATE INDEX referrer_portal_accounts_created_by_idx ON referrer_portal_accounts (created_by) WHERE created_by IS NOT NULL;

-- in-app "report ready" notices; one per report and kind, so a re-fired event never doubles them
CREATE TABLE referrer_portal_notifications (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    referrer_id uuid NOT NULL,
    order_id uuid NOT NULL,
    report_id uuid NOT NULL,
    kind varchar(20) NOT NULL DEFAULT 'report_ready' CHECK (kind IN ('report_ready','report_amended')),
    read_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, referrer_id) REFERENCES referrers (company_id, id),
    FOREIGN KEY (company_id, order_id) REFERENCES orders (company_id, id),
    FOREIGN KEY (company_id, report_id) REFERENCES reports (company_id, id)
);
CREATE UNIQUE INDEX referrer_portal_notifications_uq ON referrer_portal_notifications (referrer_id, report_id, kind);
CREATE INDEX referrer_portal_notifications_inbox_idx ON referrer_portal_notifications (company_id, referrer_id, created_at DESC);
CREATE INDEX referrer_portal_notifications_order_idx ON referrer_portal_notifications (company_id, order_id);
CREATE INDEX referrer_portal_notifications_report_idx ON referrer_portal_notifications (company_id, report_id);

-- per-patient consent: may the referring doctor open this patient's reports? inherit = follow the company default (setting referrer_portal.reports_default)
ALTER TABLE patients ADD COLUMN referrer_report_access varchar(7) NOT NULL DEFAULT 'inherit' CHECK (referrer_report_access IN ('inherit','allow','deny'));
-- a confidential test (HIV, psychiatric drug screen ...) is never released to a referring doctor through the portal: the report goes to the patient
ALTER TABLE tests ADD COLUMN is_confidential boolean NOT NULL DEFAULT false;
SQL);

        DefaultRoles::upgradeExisting(null, createMissing: false);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE tests DROP COLUMN IF EXISTS is_confidential;
ALTER TABLE patients DROP COLUMN IF EXISTS referrer_report_access;
DROP TABLE IF EXISTS referrer_portal_notifications;
DROP TABLE IF EXISTS referrer_portal_accounts;
DROP INDEX IF EXISTS users_referrer_account_idx;
DELETE FROM users WHERE account_type = 'referrer';
ALTER TABLE users DROP CONSTRAINT IF EXISTS users_account_type_check;
ALTER TABLE users ADD CONSTRAINT users_account_type_check CHECK (account_type IN ('staff','patient'));
SQL);
    }
};
