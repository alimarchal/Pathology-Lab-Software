<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Evidence that the Terms and Conditions were accepted during installation: which version (and its SHA-256), who, from which address, when.
// Append-only by convention (the installer is the only writer). Not tenant data: the optional company_id only records which company the install created.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE install_acceptances (
    id uuid PRIMARY KEY,
    terms_version varchar(60) NOT NULL,
    terms_sha256 char(64) NOT NULL,
    accepted_by varchar(150) NOT NULL,
    ip_address varchar(45),
    channel varchar(10) NOT NULL DEFAULT 'web' CHECK (channel IN ('web','cli')),
    accepted_at timestamptz NOT NULL,
    company_id uuid REFERENCES companies (id),
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX install_acceptances_company_idx ON install_acceptances (company_id) WHERE company_id IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS install_acceptances');
    }
};
