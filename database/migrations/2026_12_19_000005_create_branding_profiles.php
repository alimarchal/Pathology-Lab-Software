<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw PostgreSQL DDL (composite tenant FKs, CHECKs, partial indexes). Each migration is one transaction.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Look of every printed document of a company (branch row overrides the company-wide row). Changing header, footer, logo, colours or
-- letterhead needs no code. report_templates (existing) stay the per-department PAGE LAYOUTS and point at a branding profile.
-- header/footer blocks: {"left":["line","line"],"center":[...],"right":[...]} (plain text; escaped on render).
-- letterhead_mode: full = our header+footer printed; compact = slim running header; blank_preprinted = nothing printed in the
-- header/footer area (pre-printed paper), only the margins below are reserved.
CREATE TABLE branding_profiles (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid,
    name varchar(120) NOT NULL,
    logo_disk varchar(30),
    logo_path varchar(500),
    header_mode varchar(5) NOT NULL DEFAULT 'text' CHECK (header_mode IN ('image','text','none')),
    header_image_path varchar(500),
    header_blocks jsonb NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(header_blocks) = 'object'),
    footer_mode varchar(5) NOT NULL DEFAULT 'text' CHECK (footer_mode IN ('image','text','none')),
    footer_image_path varchar(500),
    footer_blocks jsonb NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(footer_blocks) = 'object'),
    letterhead_mode varchar(16) NOT NULL DEFAULT 'full' CHECK (letterhead_mode IN ('full','compact','blank_preprinted')),
    margin_top_mm smallint NOT NULL DEFAULT 35 CHECK (margin_top_mm BETWEEN 0 AND 120),
    margin_bottom_mm smallint NOT NULL DEFAULT 25 CHECK (margin_bottom_mm BETWEEN 0 AND 120),
    accent_color char(7) NOT NULL DEFAULT '#0B5FA5' CHECK (accent_color ~ '^#[0-9A-Fa-f]{6}$'),
    font_family varchar(15) NOT NULL DEFAULT 'sans' CHECK (font_family IN ('sans','serif','mono','urdu_nastaliq','urdu_naskh')),
    base_font_size smallint NOT NULL DEFAULT 10 CHECK (base_font_size BETWEEN 7 AND 14),
    signature_layout varchar(6) NOT NULL DEFAULT 'right' CHECK (signature_layout IN ('left','center','right','split')),
    watermark_text varchar(60),
    watermark_logo_path varchar(500),
    watermark_opacity numeric(3,2) NOT NULL DEFAULT 0.08 CHECK (watermark_opacity BETWEEN 0 AND 1),
    footer_cta_text varchar(255),
    disclaimer text,
    show_qr boolean NOT NULL DEFAULT true,
    show_barcode boolean NOT NULL DEFAULT true,
    show_page_numbers boolean NOT NULL DEFAULT true,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    CHECK (header_mode <> 'image' OR header_image_path IS NOT NULL),
    CHECK (footer_mode <> 'image' OR footer_image_path IS NOT NULL)
);
CREATE UNIQUE INDEX branding_profiles_scope_uq ON branding_profiles (company_id, COALESCE(branch_id, '00000000-0000-0000-0000-000000000000'::uuid)) WHERE deleted_at IS NULL;
CREATE INDEX branding_profiles_branch_idx ON branding_profiles (company_id, branch_id) WHERE branch_id IS NOT NULL;

-- Per-department page layout (report_templates.department_id) can use its own branding; NULL = the company/branch profile.
ALTER TABLE report_templates
    ADD COLUMN branding_profile_id uuid,
    ADD COLUMN report_kind varchar(10) NOT NULL DEFAULT 'lab' CHECK (report_kind IN ('lab','narrative')),
    ADD CONSTRAINT report_templates_branding_fk FOREIGN KEY (company_id, branding_profile_id) REFERENCES branding_profiles (company_id, id);
CREATE INDEX report_templates_branding_idx ON report_templates (company_id, branding_profile_id) WHERE branding_profile_id IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE report_templates DROP CONSTRAINT IF EXISTS report_templates_branding_fk, DROP COLUMN IF EXISTS branding_profile_id, DROP COLUMN IF EXISTS report_kind;
DROP TABLE IF EXISTS branding_profiles CASCADE;
SQL);
    }
};
