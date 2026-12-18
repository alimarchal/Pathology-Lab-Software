<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// "Not performed": the technician switches one parameter off for THIS order line (with a reason) instead of leaving it blank.
// It is not a result row, so it can never block verification/approval and can never reach a printed report; entering a value later removes it.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE result_skips (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    order_item_id uuid NOT NULL,
    parameter_id uuid NOT NULL,
    reason varchar(200) NOT NULL CHECK (length(btrim(reason)) > 0),
    skipped_by uuid NOT NULL,
    skipped_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    UNIQUE (order_item_id, parameter_id),
    FOREIGN KEY (company_id, order_item_id) REFERENCES order_items (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, parameter_id) REFERENCES test_parameters (company_id, id),
    FOREIGN KEY (company_id, skipped_by) REFERENCES users (company_id, id)
);
CREATE INDEX result_skips_param_idx ON result_skips (company_id, parameter_id);
CREATE INDEX result_skips_user_idx ON result_skips (skipped_by);
SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS result_skips CASCADE');
    }
};
