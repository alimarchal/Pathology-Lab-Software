<?php

use App\Support\Rbac\DefaultRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Branch-to-branch sample referral inside ONE company (addendum 21 point 5). The tube keeps its branch (collection branch), order, invoice and
// barcode; a transfer row records where it travels. Composite (company_id, id) FKs make a cross-company transfer impossible in the database.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE sample_transfers (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    sample_id uuid NOT NULL,
    from_branch_id uuid NOT NULL,
    to_branch_id uuid NOT NULL,
    manifest_no varchar(40) NOT NULL,
    status varchar(10) NOT NULL DEFAULT 'requested' CHECK (status IN ('requested','in_transit','received','rejected','cancelled')),
    reason varchar(255),
    courier varchar(120),
    temperature_note varchar(120),
    condition_note varchar(255),
    requested_by uuid NOT NULL,
    requested_at timestamptz NOT NULL DEFAULT now(),
    dispatched_by uuid,
    dispatched_at timestamptz,
    received_by uuid,
    received_at timestamptz,
    rejected_by uuid,
    rejected_at timestamptz,
    rejection_note varchar(255),
    cancelled_by uuid,
    cancelled_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, sample_id) REFERENCES samples (company_id, id),
    FOREIGN KEY (company_id, from_branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, to_branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, requested_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, dispatched_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, received_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, rejected_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, cancelled_by) REFERENCES users (company_id, id),
    CHECK (from_branch_id <> to_branch_id),
    CHECK (status <> 'in_transit' OR dispatched_at IS NOT NULL),
    CHECK (status <> 'received' OR (received_at IS NOT NULL AND received_by IS NOT NULL AND dispatched_at IS NOT NULL)),
    CHECK (status <> 'rejected' OR (rejected_at IS NOT NULL AND rejected_by IS NOT NULL AND rejection_note IS NOT NULL)),
    CHECK (status <> 'cancelled' OR cancelled_at IS NOT NULL)
);
-- one live transfer per tube: a tube cannot be on two manifests at once (rejected / cancelled ones are history)
CREATE UNIQUE INDEX sample_transfers_live_uq ON sample_transfers (sample_id) WHERE status IN ('requested','in_transit','received');
CREATE INDEX sample_transfers_to_idx ON sample_transfers (company_id, to_branch_id, status, sample_id);
CREATE INDEX sample_transfers_from_idx ON sample_transfers (company_id, from_branch_id, status);
CREATE INDEX sample_transfers_manifest_idx ON sample_transfers (company_id, manifest_no);
CREATE INDEX sample_transfers_requested_by_idx ON sample_transfers (requested_by);
CREATE INDEX sample_transfers_dispatched_by_idx ON sample_transfers (dispatched_by) WHERE dispatched_by IS NOT NULL;
CREATE INDEX sample_transfers_received_by_idx ON sample_transfers (received_by) WHERE received_by IS NOT NULL;
CREATE INDEX sample_transfers_rejected_by_idx ON sample_transfers (rejected_by) WHERE rejected_by IS NOT NULL;
CREATE INDEX sample_transfers_cancelled_by_idx ON sample_transfers (cancelled_by) WHERE cancelled_by IS NOT NULL;
SQL);

        // Branch Manager no longer holds branches.view_all by default; only roles that still equal the stock set are changed.
        DefaultRoles::upgradeRetired();
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS sample_transfers');
    }
};
