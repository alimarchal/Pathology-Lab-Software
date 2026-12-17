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
-- companies = tenant root. One row for a single-lab install, many rows when sold as SaaS.
CREATE TABLE companies (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    name        varchar(150) NOT NULL,
    legal_name  varchar(200),
    slug        varchar(80)  NOT NULL,
    ntn         varchar(30),
    phone       varchar(30),
    email       varchar(190),
    address     text,
    city        varchar(100),
    country     char(2)      NOT NULL DEFAULT 'PK',
    currency    char(3)      NOT NULL DEFAULT 'PKR',
    timezone    varchar(64)  NOT NULL DEFAULT 'Asia/Karachi',
    locale      varchar(5)   NOT NULL DEFAULT 'en',
    logo_path   varchar(255),
    is_active   boolean      NOT NULL DEFAULT true,
    created_at  timestamptz  NOT NULL DEFAULT now(),
    updated_at  timestamptz  NOT NULL DEFAULT now(),
    deleted_at  timestamptz
);
CREATE UNIQUE INDEX companies_slug_uq ON companies (lower(slug)) WHERE deleted_at IS NULL;

-- UNIQUE (company_id, id) on every tenant table is the target of child composite FKs,
-- so a child row can never reference a parent belonging to another company.
CREATE TABLE branches (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id  bigint       NOT NULL REFERENCES companies (id),
    code        varchar(20)  NOT NULL,
    name        varchar(150) NOT NULL,
    phone       varchar(30),
    email       varchar(190),
    address     text,
    city        varchar(100),
    is_main     boolean      NOT NULL DEFAULT false,
    is_active   boolean      NOT NULL DEFAULT true,
    created_at  timestamptz  NOT NULL DEFAULT now(),
    updated_at  timestamptz  NOT NULL DEFAULT now(),
    deleted_at  timestamptz,
    UNIQUE (company_id, id)
);
CREATE UNIQUE INDEX branches_code_uq ON branches (company_id, lower(code)) WHERE deleted_at IS NULL;
-- at most one head-office branch per company
CREATE UNIQUE INDEX branches_one_main_uq ON branches (company_id) WHERE is_main AND deleted_at IS NULL;
SQL);
    }

    public function down(): void
    {
        foreach (['branches', 'companies'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table} CASCADE");
        }
    }
};
