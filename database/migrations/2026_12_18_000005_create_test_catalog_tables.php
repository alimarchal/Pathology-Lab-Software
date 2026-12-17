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
-- Report layouts are created before tests so tests can point at a preferred template.
CREATE TABLE report_templates (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    branch_id bigint,
    name varchar(120) NOT NULL,
    department_id bigint,
    paper_size varchar(10) NOT NULL DEFAULT 'A4' CHECK (paper_size IN ('A4','A5','Letter','thermal')),
    orientation varchar(10) NOT NULL DEFAULT 'portrait' CHECK (orientation IN ('portrait','landscape')),
    language varchar(5) NOT NULL DEFAULT 'en' CHECK (language IN ('en','ur','en_ur')),
    header_html text, footer_html text,
    layout jsonb NOT NULL DEFAULT '{}'::jsonb,
    show_logo boolean NOT NULL DEFAULT true,
    is_default boolean NOT NULL DEFAULT false,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, department_id) REFERENCES departments (company_id, id)
);
CREATE UNIQUE INDEX report_templates_name_uq ON report_templates (company_id, lower(name)) WHERE deleted_at IS NULL;
CREATE UNIQUE INDEX report_templates_one_default_uq ON report_templates (company_id, COALESCE(department_id, 0)) WHERE is_default AND deleted_at IS NULL;
CREATE INDEX report_templates_branch_idx ON report_templates (company_id, branch_id);
CREATE INDEX report_templates_department_idx ON report_templates (company_id, department_id);

-- One catalog for everything orderable singly. base_price is the walk-in fallback; price_list_items override it.
CREATE TABLE tests (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    department_id bigint NOT NULL,
    category_id bigint,
    code varchar(30) NOT NULL,
    name varchar(200) NOT NULL,
    short_name varchar(60),
    sample_type_id bigint,
    container_id bigint,
    method_id bigint,
    report_template_id bigint,
    applicable_sex varchar(6) NOT NULL DEFAULT 'any' CHECK (applicable_sex IN ('any','male','female')),
    sample_volume_ml numeric(7,2) CHECK (sample_volume_ml > 0),
    tat_hours integer NOT NULL DEFAULT 24 CHECK (tat_hours > 0),
    fasting_required boolean NOT NULL DEFAULT false,
    preparation text,
    base_price numeric(14,2) NOT NULL DEFAULT 0 CHECK (base_price >= 0),
    is_outsourced boolean NOT NULL DEFAULT false,
    sort_order integer NOT NULL DEFAULT 0,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, department_id)      REFERENCES departments (company_id, id),
    FOREIGN KEY (company_id, category_id)        REFERENCES test_categories (company_id, id),
    FOREIGN KEY (company_id, sample_type_id)     REFERENCES sample_types (company_id, id),
    FOREIGN KEY (company_id, container_id)       REFERENCES containers (company_id, id),
    FOREIGN KEY (company_id, method_id)          REFERENCES methods (company_id, id),
    FOREIGN KEY (company_id, report_template_id) REFERENCES report_templates (company_id, id)
);
CREATE UNIQUE INDEX tests_code_uq ON tests (company_id, lower(code)) WHERE deleted_at IS NULL;
CREATE INDEX tests_department_idx  ON tests (company_id, department_id) WHERE deleted_at IS NULL;
CREATE INDEX tests_category_idx    ON tests (company_id, category_id);
CREATE INDEX tests_sample_type_idx ON tests (company_id, sample_type_id);
CREATE INDEX tests_container_idx   ON tests (company_id, container_id);
CREATE INDEX tests_method_idx      ON tests (company_id, method_id);
CREATE INDEX tests_template_idx    ON tests (company_id, report_template_id);
-- covering index for the order-entry picker (active tests list with price, no heap hit)
CREATE INDEX tests_picker_idx ON tests (company_id, sort_order, name) INCLUDE (code, base_price) WHERE is_active AND deleted_at IS NULL;

-- synonyms / local names ("sugar" -> glucose) so reception search finds tests
CREATE TABLE test_aliases (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    test_id bigint NOT NULL,
    alias varchar(200) NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, test_id) REFERENCES tests (company_id, id) ON DELETE CASCADE
);
CREATE UNIQUE INDEX test_aliases_uq ON test_aliases (test_id, lower(alias));
CREATE INDEX test_aliases_company_idx ON test_aliases (company_id, test_id);

-- A parameter is either a printable heading/group (kind='heading') or a measurable analyte.
-- parent_id builds the group tree inside one test (old schema had two overlapping catalogs).
CREATE TABLE test_parameters (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    test_id bigint NOT NULL,
    parent_id bigint,
    kind varchar(10) NOT NULL DEFAULT 'parameter' CHECK (kind IN ('parameter','heading')),
    code varchar(30) NOT NULL,
    name varchar(200) NOT NULL,
    unit_id bigint,
    result_type varchar(10) CHECK (result_type IN ('numeric','text','option','formula')),
    decimals smallint CHECK (decimals BETWEEN 0 AND 6),
    formula text,
    sort_order integer NOT NULL DEFAULT 0,
    is_reportable boolean NOT NULL DEFAULT true,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, test_id)   REFERENCES tests (company_id, id),
    FOREIGN KEY (company_id, parent_id) REFERENCES test_parameters (company_id, id),
    FOREIGN KEY (company_id, unit_id)   REFERENCES units (company_id, id),
    CHECK ((kind = 'heading' AND result_type IS NULL) OR (kind = 'parameter' AND result_type IS NOT NULL)),
    CHECK ((result_type = 'formula') = (formula IS NOT NULL)),
    CHECK (parent_id IS NULL OR parent_id <> id)
);
CREATE UNIQUE INDEX test_parameters_code_uq ON test_parameters (test_id, lower(code)) WHERE deleted_at IS NULL;
CREATE INDEX test_parameters_test_idx   ON test_parameters (company_id, test_id, sort_order) WHERE deleted_at IS NULL;
CREATE INDEX test_parameters_parent_idx ON test_parameters (company_id, parent_id);
CREATE INDEX test_parameters_unit_idx   ON test_parameters (company_id, unit_id);

-- choices for result_type='option' (Positive/Negative, Reactive...)
CREATE TABLE parameter_options (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    parameter_id bigint NOT NULL,
    label varchar(120) NOT NULL,
    is_abnormal boolean NOT NULL DEFAULT false,
    sort_order integer NOT NULL DEFAULT 0,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, parameter_id) REFERENCES test_parameters (company_id, id) ON DELETE CASCADE
);
CREATE UNIQUE INDEX parameter_options_label_uq ON parameter_options (parameter_id, lower(label));

-- Age in days (not free text), one sex enum, critical limits. age_max_days NULL = no upper bound.
-- Results copy these values (snapshot) so editing a range never rewrites old reports.
CREATE TABLE reference_ranges (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    parameter_id bigint NOT NULL,
    sex varchar(6) NOT NULL DEFAULT 'any' CHECK (sex IN ('any','male','female')),
    age_min_days integer NOT NULL DEFAULT 0 CHECK (age_min_days >= 0),
    age_max_days integer,
    low numeric(18,6), high numeric(18,6),
    critical_low numeric(18,6), critical_high numeric(18,6),
    text_range varchar(255),
    condition varchar(60),
    method_id bigint,
    effective_from date NOT NULL DEFAULT DATE '2000-01-01',
    effective_to date,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, parameter_id) REFERENCES test_parameters (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, method_id) REFERENCES methods (company_id, id),
    CHECK (age_max_days IS NULL OR age_max_days > age_min_days),
    CHECK (low IS NULL OR high IS NULL OR low <= high),
    CHECK (critical_low IS NULL OR low IS NULL OR critical_low <= low),
    CHECK (critical_high IS NULL OR high IS NULL OR critical_high >= high),
    CHECK (effective_to IS NULL OR effective_to > effective_from),
    CHECK (low IS NOT NULL OR high IS NOT NULL OR text_range IS NOT NULL)
);
CREATE INDEX reference_ranges_lookup_idx ON reference_ranges (parameter_id, sex, age_min_days) WHERE deleted_at IS NULL;
CREATE INDEX reference_ranges_company_idx ON reference_ranges (company_id, parameter_id);
CREATE INDEX reference_ranges_method_idx ON reference_ranges (company_id, method_id);
-- two live ranges for the same parameter+sex may not overlap in age AND date (needs btree_gist; skipped if unavailable)
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'btree_gist') THEN
        ALTER TABLE reference_ranges ADD CONSTRAINT reference_ranges_no_overlap EXCLUDE USING gist (
            parameter_id WITH =, sex WITH =,
            int4range(age_min_days, COALESCE(age_max_days, 2147483647), '[)') WITH &&,
            daterange(effective_from, effective_to, '[)') WITH &&
        ) WHERE (deleted_at IS NULL);
    END IF;
END $$;

-- profiles / panels sold at a package price
CREATE TABLE packages (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    code varchar(30) NOT NULL,
    name varchar(200) NOT NULL,
    description text,
    price numeric(14,2) NOT NULL DEFAULT 0 CHECK (price >= 0),
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id)
);
CREATE UNIQUE INDEX packages_code_uq ON packages (company_id, lower(code)) WHERE deleted_at IS NULL;

CREATE TABLE package_items (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    package_id bigint NOT NULL,
    test_id bigint NOT NULL,
    sort_order integer NOT NULL DEFAULT 0,
    FOREIGN KEY (company_id, package_id) REFERENCES packages (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, test_id) REFERENCES tests (company_id, id),
    UNIQUE (package_id, test_id)
);
CREATE INDEX package_items_test_idx ON package_items (company_id, test_id);

-- exactly one of test_id / package_id is priced per row; a tariff prices an item once
CREATE TABLE price_list_items (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    price_list_id bigint NOT NULL,
    test_id bigint,
    package_id bigint,
    price numeric(14,2) NOT NULL CHECK (price >= 0),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, price_list_id) REFERENCES price_lists (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, test_id) REFERENCES tests (company_id, id),
    FOREIGN KEY (company_id, package_id) REFERENCES packages (company_id, id),
    CHECK (num_nonnulls(test_id, package_id) = 1)
);
CREATE UNIQUE INDEX price_list_items_test_uq ON price_list_items (price_list_id, test_id) WHERE test_id IS NOT NULL;
CREATE UNIQUE INDEX price_list_items_package_uq ON price_list_items (price_list_id, package_id) WHERE package_id IS NOT NULL;
CREATE INDEX price_list_items_test_idx ON price_list_items (company_id, test_id) WHERE test_id IS NOT NULL;
CREATE INDEX price_list_items_package_idx ON price_list_items (company_id, package_id) WHERE package_id IS NOT NULL;

-- clinical interpretation text printed under a test (optionally a single parameter)
CREATE TABLE interpretations (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    test_id bigint NOT NULL,
    title varchar(150) NOT NULL,
    body text NOT NULL,
    language varchar(2) NOT NULL DEFAULT 'en' CHECK (language IN ('en','ur')),
    is_default boolean NOT NULL DEFAULT false,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    FOREIGN KEY (company_id, test_id) REFERENCES tests (company_id, id)
);
CREATE INDEX interpretations_test_idx ON interpretations (company_id, test_id) WHERE deleted_at IS NULL;

-- reusable canned comments; test_id NULL = available for every test
CREATE TABLE comments (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    test_id bigint,
    code varchar(30) NOT NULL,
    body text NOT NULL,
    language varchar(2) NOT NULL DEFAULT 'en' CHECK (language IN ('en','ur')),
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    FOREIGN KEY (company_id, test_id) REFERENCES tests (company_id, id)
);
CREATE UNIQUE INDEX comments_code_uq ON comments (company_id, lower(code)) WHERE deleted_at IS NULL;
CREATE INDEX comments_test_idx ON comments (company_id, test_id);

-- fixed notes printed on reports; attach to a test, a template, or neither (= everywhere)
CREATE TABLE print_notes (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    test_id bigint,
    report_template_id bigint,
    placement varchar(15) NOT NULL DEFAULT 'footer' CHECK (placement IN ('header','after_results','footer')),
    body text NOT NULL,
    sort_order integer NOT NULL DEFAULT 0,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    FOREIGN KEY (company_id, test_id) REFERENCES tests (company_id, id),
    FOREIGN KEY (company_id, report_template_id) REFERENCES report_templates (company_id, id)
);
CREATE INDEX print_notes_test_idx ON print_notes (company_id, test_id);
CREATE INDEX print_notes_template_idx ON print_notes (company_id, report_template_id);

-- fuzzy search on test names/aliases (pg_trgm)
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'pg_trgm') THEN
        CREATE INDEX tests_name_trgm_idx ON tests USING gin (name gin_trgm_ops);
        CREATE INDEX tests_code_trgm_idx ON tests USING gin (code gin_trgm_ops);
        CREATE INDEX test_aliases_trgm_idx ON test_aliases USING gin (alias gin_trgm_ops);
    END IF;
END $$;
SQL);
    }

    public function down(): void
    {
        foreach (['print_notes', 'comments', 'interpretations', 'price_list_items', 'package_items', 'packages', 'reference_ranges', 'parameter_options', 'test_parameters', 'test_aliases', 'tests', 'report_templates'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table} CASCADE");
        }
    }
};
