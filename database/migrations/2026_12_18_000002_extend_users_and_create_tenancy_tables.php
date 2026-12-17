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
-- users stays one global table (login by e-mail). company_id is NULL only for platform super-admins.
ALTER TABLE users
    ADD COLUMN company_id        bigint REFERENCES companies (id),
    ADD COLUMN default_branch_id bigint,
    ADD COLUMN phone             varchar(30),
    ADD COLUMN is_active         boolean NOT NULL DEFAULT true,
    ADD COLUMN last_login_at     timestamptz,
    ADD COLUMN deleted_at        timestamptz,
    ADD CONSTRAINT users_company_id_id_uq UNIQUE (company_id, id),
    ADD CONSTRAINT users_default_branch_fk FOREIGN KEY (company_id, default_branch_id) REFERENCES branches (company_id, id),
    ADD CONSTRAINT users_branch_requires_company_chk CHECK (default_branch_id IS NULL OR company_id IS NOT NULL);
CREATE INDEX users_company_idx ON users (company_id) WHERE deleted_at IS NULL;

-- which branches a user may work in (the "current branch" is picked from this set at login)
CREATE TABLE branch_user (
    company_id  bigint      NOT NULL,
    user_id     bigint      NOT NULL,
    branch_id   bigint      NOT NULL,
    created_at  timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (user_id, branch_id),
    FOREIGN KEY (company_id, user_id)   REFERENCES users (company_id, id)    ON DELETE CASCADE,
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id) ON DELETE CASCADE
);
CREATE INDEX branch_user_branch_idx ON branch_user (company_id, branch_id);

-- branch_id NULL = company-wide setting; a branch row overrides it.
CREATE TABLE settings (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id  bigint       NOT NULL REFERENCES companies (id),
    branch_id   bigint,
    "group"     varchar(50)  NOT NULL,
    key         varchar(100) NOT NULL,
    value       jsonb        NOT NULL DEFAULT 'null'::jsonb,
    created_at  timestamptz  NOT NULL DEFAULT now(),
    updated_at  timestamptz  NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id) ON DELETE CASCADE
);
CREATE UNIQUE INDEX settings_scope_key_uq ON settings (company_id, COALESCE(branch_id, 0), key);
CREATE INDEX settings_branch_idx ON settings (company_id, branch_id);
SQL);
    }

    public function down(): void
    {
        foreach (['settings', 'branch_user'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table} CASCADE");
        }

        DB::unprepared(<<<'SQL'
ALTER TABLE users
    DROP CONSTRAINT IF EXISTS users_branch_requires_company_chk,
    DROP CONSTRAINT IF EXISTS users_default_branch_fk,
    DROP CONSTRAINT IF EXISTS users_company_id_id_uq,
    DROP COLUMN IF EXISTS deleted_at,
    DROP COLUMN IF EXISTS last_login_at,
    DROP COLUMN IF EXISTS is_active,
    DROP COLUMN IF EXISTS phone,
    DROP COLUMN IF EXISTS default_branch_id,
    DROP COLUMN IF EXISTS company_id;
SQL);
    }
};
