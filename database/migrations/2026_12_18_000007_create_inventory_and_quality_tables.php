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
CREATE TABLE suppliers (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    code varchar(30) NOT NULL, name varchar(200) NOT NULL,
    contact_person varchar(150), phone varchar(30), email varchar(190), address text, ntn varchar(30),
    payment_terms_days smallint NOT NULL DEFAULT 30 CHECK (payment_terms_days >= 0),
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id)
);
CREATE UNIQUE INDEX suppliers_code_uq ON suppliers (company_id, lower(code)) WHERE deleted_at IS NULL;

-- stock item master; quantities are tracked per branch in stock_batches (not here)
CREATE TABLE items (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    sku varchar(40) NOT NULL, name varchar(200) NOT NULL,
    category varchar(15) NOT NULL DEFAULT 'reagent' CHECK (category IN ('reagent','consumable','kit','calibrator','control','general')),
    uom varchar(20) NOT NULL DEFAULT 'pcs',
    reorder_level numeric(14,3) NOT NULL DEFAULT 0 CHECK (reorder_level >= 0),
    reorder_qty numeric(14,3) NOT NULL DEFAULT 0 CHECK (reorder_qty >= 0),
    track_expiry boolean NOT NULL DEFAULT true,
    standard_cost numeric(14,2) NOT NULL DEFAULT 0 CHECK (standard_cost >= 0),
    preferred_supplier_id bigint,
    storage_condition varchar(80),
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, preferred_supplier_id) REFERENCES suppliers (company_id, id)
);
CREATE UNIQUE INDEX items_sku_uq ON items (company_id, lower(sku)) WHERE deleted_at IS NULL;
CREATE INDEX items_supplier_idx ON items (company_id, preferred_supplier_id);
CREATE INDEX items_name_idx ON items (company_id, lower(name)) WHERE deleted_at IS NULL;

CREATE TABLE purchase_orders (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    branch_id bigint NOT NULL,
    po_no varchar(30) NOT NULL,
    supplier_id bigint NOT NULL,
    status varchar(20) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','sent','partially_received','received','cancelled')),
    ordered_at date NOT NULL DEFAULT CURRENT_DATE,
    expected_at date,
    notes text,
    created_by bigint,
    approved_by bigint,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, supplier_id) REFERENCES suppliers (company_id, id),
    CHECK (expected_at IS NULL OR expected_at >= ordered_at)
);
CREATE UNIQUE INDEX purchase_orders_no_uq ON purchase_orders (branch_id, po_no);
CREATE INDEX purchase_orders_supplier_idx ON purchase_orders (company_id, supplier_id);
CREATE INDEX purchase_orders_open_idx ON purchase_orders (company_id, branch_id, status) WHERE status IN ('draft','sent','partially_received');

CREATE TABLE purchase_order_lines (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    purchase_order_id bigint NOT NULL,
    item_id bigint NOT NULL,
    qty_ordered numeric(14,3) NOT NULL CHECK (qty_ordered > 0),
    unit_cost numeric(14,2) NOT NULL CHECK (unit_cost >= 0),
    UNIQUE (company_id, id),
    UNIQUE (purchase_order_id, item_id),
    FOREIGN KEY (company_id, purchase_order_id) REFERENCES purchase_orders (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, item_id) REFERENCES items (company_id, id)
);
CREATE INDEX purchase_order_lines_item_idx ON purchase_order_lines (company_id, item_id);

-- receipt header; its lines are the stock_batches created by it (one batch = one received line)
CREATE TABLE goods_receipts (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    branch_id bigint NOT NULL,
    grn_no varchar(30) NOT NULL,
    purchase_order_id bigint,
    supplier_id bigint NOT NULL,
    supplier_invoice_no varchar(60),
    received_at timestamptz NOT NULL DEFAULT now(),
    received_by bigint,
    notes text,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, purchase_order_id) REFERENCES purchase_orders (company_id, id),
    FOREIGN KEY (company_id, supplier_id) REFERENCES suppliers (company_id, id)
);
CREATE UNIQUE INDEX goods_receipts_no_uq ON goods_receipts (branch_id, grn_no);
CREATE INDEX goods_receipts_po_idx ON goods_receipts (company_id, purchase_order_id);
CREATE INDEX goods_receipts_supplier_idx ON goods_receipts (company_id, supplier_id);
CREATE INDEX goods_receipts_received_by_idx ON goods_receipts (received_by);

-- quantity_on_hand is a cache of SUM(stock_movements.quantity) for the batch, updated in the same transaction
-- as each movement; the CHECK makes negative stock impossible even under concurrent issues (row lock).
CREATE TABLE stock_batches (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    branch_id bigint NOT NULL,
    item_id bigint NOT NULL,
    batch_no varchar(60) NOT NULL DEFAULT 'DEFAULT',
    expiry_date date,
    goods_receipt_id bigint,
    purchase_order_line_id bigint,
    quantity_received numeric(14,3) NOT NULL CHECK (quantity_received >= 0),
    quantity_on_hand numeric(14,3) NOT NULL CHECK (quantity_on_hand >= 0),
    unit_cost numeric(14,2) NOT NULL DEFAULT 0 CHECK (unit_cost >= 0),
    is_quarantined boolean NOT NULL DEFAULT false,
    received_at timestamptz NOT NULL DEFAULT now(),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, item_id) REFERENCES items (company_id, id),
    FOREIGN KEY (company_id, goods_receipt_id) REFERENCES goods_receipts (company_id, id),
    FOREIGN KEY (company_id, purchase_order_line_id) REFERENCES purchase_order_lines (company_id, id)
);
CREATE UNIQUE INDEX stock_batches_uq ON stock_batches (branch_id, item_id, batch_no);
-- FEFO picking: earliest-expiring batch that still has stock
CREATE INDEX stock_batches_fefo_idx ON stock_batches (company_id, branch_id, item_id, expiry_date NULLS LAST) INCLUDE (quantity_on_hand) WHERE quantity_on_hand > 0;
CREATE INDEX stock_batches_expiry_idx ON stock_batches (company_id, expiry_date) WHERE quantity_on_hand > 0 AND expiry_date IS NOT NULL;
CREATE INDEX stock_batches_receipt_idx ON stock_batches (company_id, goods_receipt_id);
CREATE INDEX stock_batches_po_line_idx ON stock_batches (company_id, purchase_order_line_id);

-- Append-only ledger, RANGE-partitioned yearly on moved_at (PK includes the partition key). Nothing references it.
-- item/branch are derived through the batch (no duplicated columns). quantity is signed: + in, - out.
-- Ops: add next year's partition before 1 January; rows outside any range land in stock_movements_default.
CREATE TABLE stock_movements (
    id bigint GENERATED ALWAYS AS IDENTITY,
    moved_at timestamptz NOT NULL DEFAULT now(),
    company_id bigint NOT NULL REFERENCES companies (id),
    batch_id bigint NOT NULL,
    movement_type varchar(15) NOT NULL CHECK (movement_type IN ('opening','receipt','issue','consumption','adjustment','transfer_out','transfer_in','supplier_return','wastage')),
    quantity numeric(14,3) NOT NULL CHECK (quantity <> 0),
    unit_cost numeric(14,2) NOT NULL DEFAULT 0 CHECK (unit_cost >= 0),
    reference_type varchar(60),
    reference_id bigint,
    user_id bigint,
    note varchar(255),
    PRIMARY KEY (id, moved_at),
    FOREIGN KEY (company_id, batch_id) REFERENCES stock_batches (company_id, id),
    CHECK ((movement_type IN ('opening','receipt','transfer_in') AND quantity > 0)
        OR (movement_type IN ('issue','consumption','transfer_out','supplier_return','wastage') AND quantity < 0)
        OR movement_type = 'adjustment')
) PARTITION BY RANGE (moved_at);
CREATE TABLE stock_movements_default PARTITION OF stock_movements DEFAULT;
DO $$
DECLARE y int;
BEGIN
    FOR y IN 2026..2029 LOOP
        EXECUTE format('CREATE TABLE stock_movements_%s PARTITION OF stock_movements FOR VALUES FROM (%L) TO (%L)',
                       y, y || '-01-01 00:00:00+00', (y + 1) || '-01-01 00:00:00+00');
    END LOOP;
END $$;
CREATE INDEX stock_movements_batch_idx ON stock_movements (company_id, batch_id, moved_at DESC);
CREATE INDEX stock_movements_ref_idx ON stock_movements (company_id, reference_type, reference_id) WHERE reference_id IS NOT NULL;

-- reagent/consumable used per test performed (drives auto-consumption)
CREATE TABLE test_consumables (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    test_id bigint NOT NULL,
    item_id bigint NOT NULL,
    quantity_per_test numeric(14,4) NOT NULL CHECK (quantity_per_test > 0),
    UNIQUE (test_id, item_id),
    FOREIGN KEY (company_id, test_id) REFERENCES tests (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, item_id) REFERENCES items (company_id, id)
);
CREATE INDEX test_consumables_item_idx ON test_consumables (company_id, item_id);

CREATE TABLE instruments (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    branch_id bigint NOT NULL,
    department_id bigint,
    code varchar(30) NOT NULL, name varchar(150) NOT NULL,
    manufacturer varchar(120), model varchar(120), serial_no varchar(80),
    status varchar(12) NOT NULL DEFAULT 'active' CHECK (status IN ('active','maintenance','retired')),
    interface_type varchar(8) NOT NULL DEFAULT 'none' CHECK (interface_type IN ('none','hl7','astm','file')),
    installed_on date,
    calibration_due_on date,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, department_id) REFERENCES departments (company_id, id)
);
CREATE UNIQUE INDEX instruments_code_uq ON instruments (company_id, lower(code)) WHERE deleted_at IS NULL;
CREATE INDEX instruments_branch_idx ON instruments (company_id, branch_id);
CREATE INDEX instruments_department_idx ON instruments (company_id, department_id);
CREATE INDEX instruments_calibration_idx ON instruments (company_id, calibration_due_on) WHERE status <> 'retired' AND deleted_at IS NULL;

CREATE TABLE maintenance_logs (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    instrument_id bigint NOT NULL,
    kind varchar(12) NOT NULL CHECK (kind IN ('preventive','corrective','calibration','verification')),
    performed_on date NOT NULL,
    performed_by bigint,
    vendor varchar(150),
    description text,
    cost numeric(14,2) NOT NULL DEFAULT 0 CHECK (cost >= 0),
    downtime_hours numeric(6,2) NOT NULL DEFAULT 0 CHECK (downtime_hours >= 0),
    next_due_on date,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, instrument_id) REFERENCES instruments (company_id, id) ON DELETE CASCADE,
    CHECK (next_due_on IS NULL OR next_due_on >= performed_on)
);
CREATE INDEX maintenance_logs_instrument_idx ON maintenance_logs (company_id, instrument_id, performed_on DESC);
CREATE INDEX maintenance_logs_performed_by_idx ON maintenance_logs (performed_by);

-- analyzer channel code -> parameter (phase 9 driver reads this; table prepared now)
CREATE TABLE analyzer_test_maps (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    instrument_id bigint NOT NULL,
    parameter_id bigint NOT NULL,
    analyzer_code varchar(40) NOT NULL,
    multiplier numeric(12,6) NOT NULL DEFAULT 1 CHECK (multiplier <> 0),
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, instrument_id) REFERENCES instruments (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, parameter_id) REFERENCES test_parameters (company_id, id),
    UNIQUE (instrument_id, analyzer_code),
    UNIQUE (instrument_id, parameter_id)
);
CREATE INDEX analyzer_test_maps_parameter_idx ON analyzer_test_maps (company_id, parameter_id);

-- control material lot (one row per level per lot)
CREATE TABLE qc_materials (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    name varchar(150) NOT NULL,
    manufacturer varchar(120),
    lot_no varchar(60) NOT NULL,
    level smallint NOT NULL DEFAULT 1 CHECK (level BETWEEN 1 AND 5),
    expiry_date date,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id)
);
CREATE UNIQUE INDEX qc_materials_lot_uq ON qc_materials (company_id, lower(name), lot_no, level);

-- target mean/SD for a lot per parameter (+ optionally per instrument); Levey-Jennings limits come from here
CREATE TABLE qc_targets (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    material_id bigint NOT NULL,
    parameter_id bigint NOT NULL,
    instrument_id bigint,
    mean numeric(18,6) NOT NULL,
    sd numeric(18,6) NOT NULL CHECK (sd > 0),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, material_id) REFERENCES qc_materials (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, parameter_id) REFERENCES test_parameters (company_id, id),
    FOREIGN KEY (company_id, instrument_id) REFERENCES instruments (company_id, id)
);
CREATE UNIQUE INDEX qc_targets_uq ON qc_targets (material_id, parameter_id, COALESCE(instrument_id, 0));
CREATE INDEX qc_targets_parameter_idx ON qc_targets (company_id, parameter_id);
CREATE INDEX qc_targets_instrument_idx ON qc_targets (company_id, instrument_id);

CREATE TABLE qc_runs (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL REFERENCES companies (id),
    branch_id bigint NOT NULL,
    material_id bigint NOT NULL,
    instrument_id bigint,
    run_at timestamptz NOT NULL DEFAULT now(),
    performed_by bigint,
    status varchar(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','pass','warning','fail')),
    reviewed_by bigint,
    reviewed_at timestamptz,
    corrective_action text,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, material_id) REFERENCES qc_materials (company_id, id),
    FOREIGN KEY (company_id, instrument_id) REFERENCES instruments (company_id, id)
);
CREATE INDEX qc_runs_branch_idx ON qc_runs (company_id, branch_id, run_at DESC);
CREATE INDEX qc_runs_material_idx ON qc_runs (company_id, material_id, run_at DESC);
CREATE INDEX qc_runs_instrument_idx ON qc_runs (company_id, instrument_id, run_at DESC);
CREATE INDEX qc_runs_performed_by_idx ON qc_runs (performed_by);
CREATE INDEX qc_runs_reviewed_by_idx ON qc_runs (reviewed_by);

-- target_mean/target_sd are SNAPSHOTS copied from qc_targets at run time, so later target changes keep old charts valid.
CREATE TABLE qc_results (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    qc_run_id bigint NOT NULL,
    parameter_id bigint NOT NULL,
    value numeric(18,6) NOT NULL,
    target_mean numeric(18,6) NOT NULL,
    target_sd numeric(18,6) NOT NULL CHECK (target_sd > 0),
    z_score numeric(10,4) GENERATED ALWAYS AS (round(((value - target_mean) / target_sd)::numeric, 4)) STORED,
    westgard_rule varchar(20),
    status varchar(10) NOT NULL DEFAULT 'pass' CHECK (status IN ('pass','warning','fail')),
    FOREIGN KEY (company_id, qc_run_id) REFERENCES qc_runs (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, parameter_id) REFERENCES test_parameters (company_id, id),
    UNIQUE (qc_run_id, parameter_id)
);
CREATE INDEX qc_results_parameter_idx ON qc_results (company_id, parameter_id);
-- Actor columns must belong to the same company as the row (MATCH SIMPLE: NULL actor = no check).
ALTER TABLE purchase_orders ADD CONSTRAINT purchase_orders_created_by_user_fk FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id);
ALTER TABLE purchase_orders ADD CONSTRAINT purchase_orders_approved_by_user_fk FOREIGN KEY (company_id, approved_by) REFERENCES users (company_id, id);
ALTER TABLE goods_receipts ADD CONSTRAINT goods_receipts_received_by_user_fk FOREIGN KEY (company_id, received_by) REFERENCES users (company_id, id);
ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_user_id_user_fk FOREIGN KEY (company_id, user_id) REFERENCES users (company_id, id);
ALTER TABLE maintenance_logs ADD CONSTRAINT maintenance_logs_performed_by_user_fk FOREIGN KEY (company_id, performed_by) REFERENCES users (company_id, id);
ALTER TABLE qc_runs ADD CONSTRAINT qc_runs_performed_by_user_fk FOREIGN KEY (company_id, performed_by) REFERENCES users (company_id, id);
ALTER TABLE qc_runs ADD CONSTRAINT qc_runs_reviewed_by_user_fk FOREIGN KEY (company_id, reviewed_by) REFERENCES users (company_id, id);
SQL);
    }

    public function down(): void
    {
        foreach (['qc_results', 'qc_runs', 'qc_targets', 'qc_materials', 'analyzer_test_maps', 'maintenance_logs', 'instruments', 'test_consumables', 'stock_movements', 'stock_batches', 'goods_receipts', 'purchase_order_lines', 'purchase_orders', 'items', 'suppliers'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table} CASCADE");
        }
    }
};
