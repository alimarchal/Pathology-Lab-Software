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
-- All masters: soft-deleted, code unique per company among live rows, (company_id,id) is the composite-FK target.
CREATE TABLE departments (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    code varchar(20) NOT NULL, name varchar(120) NOT NULL,
    sort_order integer NOT NULL DEFAULT 0, is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id)
);
CREATE UNIQUE INDEX departments_code_uq ON departments (company_id, lower(code)) WHERE deleted_at IS NULL;

-- a category (e.g. "Lipid profile") sits in exactly one department
CREATE TABLE test_categories (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    department_id bigint NOT NULL,
    code varchar(20) NOT NULL, name varchar(120) NOT NULL,
    sort_order integer NOT NULL DEFAULT 0, is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, department_id) REFERENCES departments (company_id, id)
);
CREATE UNIQUE INDEX test_categories_code_uq ON test_categories (company_id, lower(code)) WHERE deleted_at IS NULL;
CREATE INDEX test_categories_department_idx ON test_categories (company_id, department_id);

-- unit of measure for results (mg/dL, g/L ...). Parameters reference it with ON DELETE RESTRICT (old schema cascaded: bug).
CREATE TABLE units (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    code varchar(30) NOT NULL, name varchar(120),
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id)
);
CREATE UNIQUE INDEX units_code_uq ON units (company_id, code) WHERE deleted_at IS NULL;

CREATE TABLE sample_types (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    code varchar(20) NOT NULL, name varchar(120) NOT NULL,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id)
);
CREATE UNIQUE INDEX sample_types_code_uq ON sample_types (company_id, lower(code)) WHERE deleted_at IS NULL;

CREATE TABLE containers (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    code varchar(20) NOT NULL, name varchar(120) NOT NULL,
    cap_colour varchar(30), additive varchar(60), volume_ml numeric(7,2) CHECK (volume_ml > 0),
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id)
);
CREATE UNIQUE INDEX containers_code_uq ON containers (company_id, lower(code)) WHERE deleted_at IS NULL;

CREATE TABLE methods (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    name varchar(150) NOT NULL,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id)
);
CREATE UNIQUE INDEX methods_name_uq ON methods (company_id, lower(name)) WHERE deleted_at IS NULL;

CREATE TABLE rejection_reasons (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    code varchar(20) NOT NULL, name varchar(150) NOT NULL,
    requires_recollection boolean NOT NULL DEFAULT true,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id)
);
CREATE UNIQUE INDEX rejection_reasons_code_uq ON rejection_reasons (company_id, lower(code)) WHERE deleted_at IS NULL;

-- Items live in price_list_items (created after tests/packages). The default list is the walk-in tariff.
CREATE TABLE price_lists (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    name varchar(120) NOT NULL,
    kind varchar(15) NOT NULL DEFAULT 'walk_in' CHECK (kind IN ('walk_in','corporate','referrer','centre','insurance')),
    is_default boolean NOT NULL DEFAULT false,
    valid_from date, valid_to date,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    CHECK (valid_to IS NULL OR valid_from IS NULL OR valid_to >= valid_from)
);
CREATE UNIQUE INDEX price_lists_name_uq ON price_lists (company_id, lower(name)) WHERE deleted_at IS NULL;
CREATE UNIQUE INDEX price_lists_one_default_uq ON price_lists (company_id) WHERE is_default AND deleted_at IS NULL;
SQL);
    }

    public function down(): void
    {
        foreach (['price_lists', 'rejection_reasons', 'methods', 'containers', 'sample_types', 'units', 'test_categories', 'departments'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table} CASCADE");
        }
    }
};
