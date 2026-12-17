<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw PostgreSQL DDL (composite tenant FKs, CHECKs, partial indexes). Each migration is one transaction.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Who may enter / verify / approve results of a department. Permissions are Spatie permission NAMES (the permissions table is global,
-- so no FK); a branch row overrides the company-wide row. Defaults mirror the stock roles, so a lab with no rows still works.
-- Auto-verification (normal, non-critical analyzer results only) is OFF by default and needs explicit rules.
CREATE TABLE department_workflow_settings (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid,
    department_id uuid NOT NULL,
    enter_permission varchar(60) NOT NULL DEFAULT 'results.enter' CHECK (enter_permission ~ '^[a-z_]+\.[a-z_]+$'),
    verify_permission varchar(60) NOT NULL DEFAULT 'results.verify' CHECK (verify_permission ~ '^[a-z_]+\.[a-z_]+$'),
    approve_permission varchar(60) NOT NULL DEFAULT 'results.approve' CHECK (approve_permission ~ '^[a-z_]+\.[a-z_]+$'),
    requires_verification boolean NOT NULL DEFAULT true,
    allow_self_verification boolean NOT NULL DEFAULT false,
    critical_call_required boolean NOT NULL DEFAULT true,
    release_requires_payment boolean NOT NULL DEFAULT true,
    auto_verify_enabled boolean NOT NULL DEFAULT false,
    auto_verify_rules jsonb NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(auto_verify_rules) = 'object'),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, department_id) REFERENCES departments (company_id, id),
    CHECK (NOT auto_verify_enabled OR auto_verify_rules <> '{}'::jsonb),
    CHECK (NOT auto_verify_enabled OR requires_verification)
);
CREATE UNIQUE INDEX department_workflow_scope_uq ON department_workflow_settings (company_id, COALESCE(branch_id, '00000000-0000-0000-0000-000000000000'::uuid), department_id);
CREATE INDEX department_workflow_department_idx ON department_workflow_settings (company_id, department_id);
CREATE INDEX department_workflow_branch_idx ON department_workflow_settings (company_id, branch_id) WHERE branch_id IS NOT NULL;

-- Doctor e-signature profile (printed on reports). The image is stored on the private encrypted disk; only the path + sha256 live here.
CREATE TABLE user_signatures (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    user_id uuid NOT NULL,
    display_name varchar(150) NOT NULL,
    qualification varchar(200),
    designation varchar(120),
    registration_body varchar(80),
    registration_no varchar(60),
    signature_disk varchar(30),
    signature_path varchar(500),
    signature_sha256 char(64),
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, user_id) REFERENCES users (company_id, id),
    CHECK ((signature_path IS NULL) = (signature_sha256 IS NULL))
);
CREATE UNIQUE INDEX user_signatures_user_uq ON user_signatures (user_id) WHERE deleted_at IS NULL;
CREATE INDEX user_signatures_company_idx ON user_signatures (company_id, user_id);

-- Who signed a released report. Name/qualification/registration/signature are SNAPSHOTS: a later change of the doctor's profile
-- must never alter a report that was already printed. Append-only.
CREATE TABLE report_signers (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    report_id uuid NOT NULL,
    user_id uuid NOT NULL,
    signature_id uuid,
    role varchar(10) NOT NULL CHECK (role IN ('reporter','verifier','approver','co_signer')),
    sort_order smallint NOT NULL DEFAULT 0,
    signer_name varchar(150) NOT NULL,
    qualification varchar(200),
    designation varchar(120),
    registration_no varchar(60),
    signature_disk varchar(30),
    signature_path varchar(500),
    signed_at timestamptz NOT NULL DEFAULT now(),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, report_id) REFERENCES reports (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, user_id) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, signature_id) REFERENCES user_signatures (company_id, id)
);
CREATE UNIQUE INDEX report_signers_uq ON report_signers (report_id, user_id, role);
CREATE INDEX report_signers_report_idx ON report_signers (company_id, report_id, sort_order);
CREATE INDEX report_signers_user_idx ON report_signers (company_id, user_id);
CREATE INDEX report_signers_signature_idx ON report_signers (company_id, signature_id) WHERE signature_id IS NOT NULL;
CREATE TRIGGER report_signers_immutable BEFORE UPDATE ON report_signers FOR EACH ROW EXECUTE FUNCTION ledger_immutable();
SQL);
    }

    public function down(): void
    {
        foreach (['report_signers', 'user_signatures', 'department_workflow_settings'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table} CASCADE");
        }
    }
};
