<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// "Automatically send reports on WhatsApp": rules (company default, branch override, department override), a per-patient
// "do not WhatsApp" flag, and an idempotency key on report_deliveries so one report version never goes twice to the same number.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE whatsapp_auto_send_rules (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    scope varchar(10) NOT NULL CHECK (scope IN ('company','branch','department')),
    branch_id uuid,
    department_id uuid,
    mode varchar(20) NOT NULL DEFAULT 'off' CHECK (mode IN ('off','on_release','on_release_if_paid')),
    content varchar(5) NOT NULL DEFAULT 'pdf' CHECK (content IN ('pdf','link')),
    copy_referrer boolean NOT NULL DEFAULT false,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, department_id) REFERENCES departments (company_id, id),
    CHECK ((scope = 'company' AND branch_id IS NULL AND department_id IS NULL)
        OR (scope = 'branch' AND branch_id IS NOT NULL AND department_id IS NULL)
        OR (scope = 'department' AND department_id IS NOT NULL AND branch_id IS NULL))
);
CREATE UNIQUE INDEX whatsapp_auto_rules_company_uq ON whatsapp_auto_send_rules (company_id) WHERE scope = 'company';
CREATE UNIQUE INDEX whatsapp_auto_rules_branch_uq ON whatsapp_auto_send_rules (company_id, branch_id) WHERE scope = 'branch';
CREATE UNIQUE INDEX whatsapp_auto_rules_dept_uq ON whatsapp_auto_send_rules (company_id, department_id) WHERE scope = 'department';

ALTER TABLE patients ADD COLUMN do_not_whatsapp boolean NOT NULL DEFAULT false;

-- sha256(report id | number | kind): the same report version to the same number is created once, even under concurrency
ALTER TABLE report_deliveries ADD COLUMN auto_key char(64);
CREATE UNIQUE INDEX report_deliveries_auto_key_uq ON report_deliveries (company_id, auto_key) WHERE auto_key IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP INDEX IF EXISTS report_deliveries_auto_key_uq;
ALTER TABLE report_deliveries DROP COLUMN IF EXISTS auto_key;
ALTER TABLE patients DROP COLUMN IF EXISTS do_not_whatsapp;
DROP TABLE IF EXISTS whatsapp_auto_send_rules;
SQL);
    }
};
