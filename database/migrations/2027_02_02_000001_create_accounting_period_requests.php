<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * accounting_period_requests: a branch asks the main accountant (someone who works in every branch) to open a closed month for a late entry.
 * One waiting request per branch and month; opening the month answers every waiting request for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE accounting_period_requests (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    accounting_period_id uuid NOT NULL,
    reason varchar(300) NOT NULL CHECK (length(btrim(reason)) > 0),
    status varchar(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','opened','declined')),
    requested_by uuid NOT NULL,
    decided_by uuid,
    decided_at timestamptz,
    decision_note varchar(300),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, accounting_period_id) REFERENCES accounting_periods (company_id, id),
    FOREIGN KEY (company_id, requested_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, decided_by) REFERENCES users (company_id, id),
    CHECK ((status = 'pending') = (decided_at IS NULL)),
    CHECK (status <> 'declined' OR length(btrim(coalesce(decision_note, ''))) > 0)
);
CREATE UNIQUE INDEX accounting_period_requests_waiting_uq ON accounting_period_requests (company_id, accounting_period_id, branch_id) WHERE status = 'pending';
CREATE INDEX accounting_period_requests_period_idx ON accounting_period_requests (company_id, accounting_period_id);
CREATE INDEX accounting_period_requests_branch_idx ON accounting_period_requests (company_id, branch_id, created_at DESC);
CREATE INDEX accounting_period_requests_requested_by_idx ON accounting_period_requests (company_id, requested_by);
CREATE INDEX accounting_period_requests_decided_by_idx ON accounting_period_requests (company_id, decided_by) WHERE decided_by IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS accounting_period_requests;');
    }
};
