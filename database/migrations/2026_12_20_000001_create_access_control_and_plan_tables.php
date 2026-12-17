<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw PostgreSQL DDL (composite tenant FKs, CHECKs, partial indexes). One transaction per migration.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Plan limits live on the company so plans can be sold: NULL = unlimited / all modules.
ALTER TABLE companies
    ADD COLUMN max_branches    integer CHECK (max_branches IS NULL OR max_branches >= 1),
    ADD COLUMN max_users       integer CHECK (max_users IS NULL OR max_users >= 1),
    ADD COLUMN enabled_modules jsonb   CHECK (enabled_modules IS NULL OR jsonb_typeof(enabled_modules) = 'array');

-- Per-user counter rules + forced password change + optional TOTP 2FA (secret and recovery codes are encrypted by the app).
ALTER TABLE users
    ADD COLUMN discount_limit_percent numeric(5,2) CHECK (discount_limit_percent IS NULL OR (discount_limit_percent >= 0 AND discount_limit_percent <= 100)),
    ADD COLUMN cash_shift_rule        varchar(10) NOT NULL DEFAULT 'optional' CHECK (cash_shift_rule IN ('none','optional','required')),
    ADD COLUMN must_change_password   boolean     NOT NULL DEFAULT false,
    ADD COLUMN password_changed_at    timestamptz,
    ADD COLUMN temp_password_expires_at timestamptz,
    ADD COLUMN two_factor_secret          text,
    ADD COLUMN two_factor_recovery_codes  text,
    ADD COLUMN two_factor_confirmed_at    timestamptz;

-- Branch management by the company admin.
ALTER TABLE branches
    ADD COLUMN numbering_prefix varchar(10),
    ADD COLUMN price_list_id    uuid,
    ADD COLUMN closed_at        timestamptz,
    ADD CONSTRAINT branches_price_list_fk FOREIGN KEY (company_id, price_list_id) REFERENCES price_lists (company_id, id);
CREATE INDEX branches_price_list_idx ON branches (company_id, price_list_id) WHERE price_list_id IS NOT NULL;

-- Role metadata: where the role lands after login (counter-first), and a free-text description.
ALTER TABLE roles
    ADD COLUMN landing     varchar(30),
    ADD COLUMN description varchar(255);

-- Per-user DENY: removes one permission from one user even when a role or a direct grant gives it (checked in Gate::before).
CREATE TABLE user_permission_denies (
    id            uuid PRIMARY KEY,
    company_id    uuid NOT NULL REFERENCES companies (id),
    user_id       uuid NOT NULL,
    permission_id uuid NOT NULL REFERENCES permissions (id) ON DELETE CASCADE,
    reason        varchar(255),
    created_by    uuid,
    created_at    timestamptz NOT NULL DEFAULT now(),
    updated_at    timestamptz NOT NULL DEFAULT now(),
    UNIQUE (user_id, permission_id),
    FOREIGN KEY (company_id, user_id)    REFERENCES users (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id)
);
CREATE INDEX user_permission_denies_company_idx ON user_permission_denies (company_id, user_id);
CREATE INDEX user_permission_denies_permission_idx ON user_permission_denies (permission_id);
CREATE INDEX user_permission_denies_created_by_idx ON user_permission_denies (created_by) WHERE created_by IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS user_permission_denies;
ALTER TABLE roles DROP COLUMN IF EXISTS description, DROP COLUMN IF EXISTS landing;
DROP INDEX IF EXISTS branches_price_list_idx;
ALTER TABLE branches DROP CONSTRAINT IF EXISTS branches_price_list_fk, DROP COLUMN IF EXISTS closed_at, DROP COLUMN IF EXISTS price_list_id, DROP COLUMN IF EXISTS numbering_prefix;
ALTER TABLE users
    DROP COLUMN IF EXISTS two_factor_confirmed_at, DROP COLUMN IF EXISTS two_factor_recovery_codes, DROP COLUMN IF EXISTS two_factor_secret,
    DROP COLUMN IF EXISTS temp_password_expires_at, DROP COLUMN IF EXISTS password_changed_at, DROP COLUMN IF EXISTS must_change_password, DROP COLUMN IF EXISTS cash_shift_rule, DROP COLUMN IF EXISTS discount_limit_percent;
ALTER TABLE companies DROP COLUMN IF EXISTS enabled_modules, DROP COLUMN IF EXISTS max_users, DROP COLUMN IF EXISTS max_branches;
SQL);
    }
};
