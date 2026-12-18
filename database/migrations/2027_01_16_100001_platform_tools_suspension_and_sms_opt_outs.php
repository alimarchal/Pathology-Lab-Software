<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Platform tools: (1) a company can be suspended (is_active = false plus when/why) without touching any of its data;
// (2) SMS opt-outs per company (number kept only as a keyed HMAC + masked form, like whatsapp_opt_outs).
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE companies
    ADD COLUMN suspended_at timestamptz,
    ADD COLUMN suspension_reason varchar(255),
    ADD CONSTRAINT companies_suspended_inactive_chk CHECK (suspended_at IS NULL OR is_active = false);

CREATE TABLE sms_opt_outs (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    phone_hash char(64) NOT NULL,
    phone_masked varchar(40) NOT NULL,
    source varchar(20) NOT NULL DEFAULT 'staff' CHECK (source IN ('inbound','staff','import')),
    opted_out_at timestamptz NOT NULL DEFAULT now(),
    resumed_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, phone_hash)
);
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS sms_opt_outs;
ALTER TABLE companies DROP CONSTRAINT IF EXISTS companies_suspended_inactive_chk, DROP COLUMN IF EXISTS suspension_reason, DROP COLUMN IF EXISTS suspended_at;
SQL);
    }
};
