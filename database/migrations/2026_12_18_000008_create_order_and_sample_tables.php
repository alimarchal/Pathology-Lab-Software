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
-- order = one visit/request of one patient at one branch. Branch of children is derived through the order (BCNF).
CREATE TABLE orders (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    ulid char(26) NOT NULL UNIQUE,
    company_id bigint NOT NULL REFERENCES companies (id),
    branch_id bigint NOT NULL,
    order_no varchar(30) NOT NULL,
    patient_id bigint NOT NULL,
    referrer_id bigint,
    corporate_client_id bigint,
    collection_centre_id bigint,
    price_list_id bigint,
    source varchar(15) NOT NULL DEFAULT 'walk_in' CHECK (source IN ('walk_in','home_collection','centre','corporate')),
    status varchar(15) NOT NULL DEFAULT 'registered' CHECK (status IN ('registered','sample_collected','in_progress','completed','cancelled')),
    priority varchar(8) NOT NULL DEFAULT 'routine' CHECK (priority IN ('routine','urgent','stat')),
    clinical_notes text,
    ordered_at timestamptz NOT NULL DEFAULT now(),
    created_by bigint,
    cancelled_at timestamptz,
    cancelled_by bigint,
    cancel_reason varchar(255),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, patient_id) REFERENCES patients (company_id, id),
    FOREIGN KEY (company_id, referrer_id) REFERENCES referrers (company_id, id),
    FOREIGN KEY (company_id, corporate_client_id) REFERENCES corporate_clients (company_id, id),
    FOREIGN KEY (company_id, collection_centre_id) REFERENCES collection_centres (company_id, id),
    FOREIGN KEY (company_id, price_list_id) REFERENCES price_lists (company_id, id),
    CHECK (source <> 'corporate' OR corporate_client_id IS NOT NULL),
    CHECK (source <> 'centre' OR collection_centre_id IS NOT NULL),
    CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL))
);
CREATE UNIQUE INDEX orders_no_uq ON orders (branch_id, order_no);
CREATE INDEX orders_patient_idx ON orders (company_id, patient_id, ordered_at DESC);
CREATE INDEX orders_branch_date_idx ON orders (company_id, branch_id, ordered_at DESC);
-- operational worklists only look at open orders
CREATE INDEX orders_open_idx ON orders (company_id, branch_id, status) WHERE status IN ('registered','sample_collected','in_progress');
CREATE INDEX orders_referrer_idx ON orders (company_id, referrer_id, ordered_at DESC) WHERE referrer_id IS NOT NULL;
CREATE INDEX orders_corporate_idx ON orders (company_id, corporate_client_id) WHERE corporate_client_id IS NOT NULL;
CREATE INDEX orders_centre_idx ON orders (company_id, collection_centre_id) WHERE collection_centre_id IS NOT NULL;
CREATE INDEX orders_price_list_idx ON orders (company_id, price_list_id) WHERE price_list_id IS NOT NULL;
CREATE INDEX orders_created_by_idx ON orders (created_by);

-- A package line is expanded into child test lines (parent_item_id -> the package line). Price lives on the package
-- line; child lines carry 0. list_price/discount are SNAPSHOTS so catalog price changes never alter old orders.
CREATE TABLE order_items (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    order_id bigint NOT NULL,
    parent_item_id bigint,
    item_type varchar(8) NOT NULL CHECK (item_type IN ('test','package')),
    test_id bigint,
    package_id bigint,
    list_price numeric(14,2) NOT NULL CHECK (list_price >= 0),
    discount_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (discount_amount >= 0),
    net_price numeric(14,2) GENERATED ALWAYS AS (list_price - discount_amount) STORED,
    status varchar(15) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','sample_collected','in_progress','resulted','verified','approved','cancelled')),
    tat_due_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, order_id) REFERENCES orders (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, parent_item_id) REFERENCES order_items (company_id, id),
    FOREIGN KEY (company_id, test_id) REFERENCES tests (company_id, id),
    FOREIGN KEY (company_id, package_id) REFERENCES packages (company_id, id),
    CHECK ((item_type = 'test' AND test_id IS NOT NULL AND package_id IS NULL)
        OR (item_type = 'package' AND package_id IS NOT NULL AND test_id IS NULL)),
    CHECK (discount_amount <= list_price),
    CHECK (parent_item_id IS NULL OR parent_item_id <> id)
);
CREATE INDEX order_items_order_idx ON order_items (company_id, order_id);
CREATE INDEX order_items_parent_idx ON order_items (company_id, parent_item_id) WHERE parent_item_id IS NOT NULL;
-- the same test cannot be ordered twice on one live order
CREATE UNIQUE INDEX order_items_test_uq ON order_items (order_id, test_id) WHERE test_id IS NOT NULL AND status <> 'cancelled';
CREATE INDEX order_items_test_idx ON order_items (company_id, test_id) WHERE test_id IS NOT NULL;
CREATE INDEX order_items_package_idx ON order_items (company_id, package_id) WHERE package_id IS NOT NULL;
-- bench worklist: what still needs a result
CREATE INDEX order_items_worklist_idx ON order_items (company_id, status, tat_due_at) WHERE status IN ('sample_collected','in_progress','resulted','verified');

-- A sample is a physical tube. It has its own branch because it can be collected at one branch and processed at another.
CREATE TABLE samples (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    order_id bigint NOT NULL,
    branch_id bigint NOT NULL,
    sample_type_id bigint NOT NULL,
    container_id bigint,
    barcode varchar(40) NOT NULL,
    status varchar(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','collected','received','rejected','stored','disposed')),
    volume_ml numeric(7,2) CHECK (volume_ml > 0),
    collected_at timestamptz,
    collected_by bigint,
    received_at timestamptz,
    received_by bigint,
    rejected_at timestamptz,
    rejection_reason_id bigint,
    rejection_note varchar(255),
    storage_location varchar(60),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, order_id) REFERENCES orders (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, sample_type_id) REFERENCES sample_types (company_id, id),
    FOREIGN KEY (company_id, container_id) REFERENCES containers (company_id, id),
    FOREIGN KEY (company_id, rejection_reason_id) REFERENCES rejection_reasons (company_id, id),
    CHECK ((status = 'rejected') = (rejection_reason_id IS NOT NULL AND rejected_at IS NOT NULL)),
    CHECK (status NOT IN ('collected','received') OR collected_at IS NOT NULL),
    CHECK (status <> 'received' OR received_at IS NOT NULL)
);
CREATE UNIQUE INDEX samples_barcode_uq ON samples (company_id, barcode);
CREATE INDEX samples_order_idx ON samples (company_id, order_id);
CREATE INDEX samples_branch_status_idx ON samples (company_id, branch_id, status) WHERE status IN ('pending','collected');
CREATE INDEX samples_type_idx ON samples (company_id, sample_type_id);
CREATE INDEX samples_container_idx ON samples (company_id, container_id) WHERE container_id IS NOT NULL;
CREATE INDEX samples_reason_idx ON samples (company_id, rejection_reason_id) WHERE rejection_reason_id IS NOT NULL;
CREATE INDEX samples_collected_by_idx ON samples (collected_by);
CREATE INDEX samples_received_by_idx ON samples (received_by);

-- which order lines are run on which tube (many-to-many). Same-order consistency is checked by the service layer.
CREATE TABLE sample_order_items (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    sample_id bigint NOT NULL,
    order_item_id bigint NOT NULL,
    UNIQUE (sample_id, order_item_id),
    FOREIGN KEY (company_id, sample_id) REFERENCES samples (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, order_item_id) REFERENCES order_items (company_id, id) ON DELETE CASCADE
);
CREATE INDEX sample_order_items_item_idx ON sample_order_items (company_id, order_item_id);

CREATE TABLE home_collection_visits (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    company_id bigint NOT NULL,
    order_id bigint NOT NULL,
    phlebotomist_id bigint,
    address text NOT NULL,
    city varchar(100),
    latitude numeric(9,6) CHECK (latitude BETWEEN -90 AND 90),
    longitude numeric(9,6) CHECK (longitude BETWEEN -180 AND 180),
    contact_phone varchar(30),
    scheduled_date date NOT NULL,
    slot_start time,
    slot_end time,
    status varchar(12) NOT NULL DEFAULT 'requested' CHECK (status IN ('requested','scheduled','en_route','collected','failed','cancelled')),
    visit_charge numeric(14,2) NOT NULL DEFAULT 0 CHECK (visit_charge >= 0),
    arrived_at timestamptz,
    completed_at timestamptz,
    failure_reason varchar(255),
    notes text,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, order_id) REFERENCES orders (company_id, id) ON DELETE CASCADE,
    CHECK (slot_end IS NULL OR slot_start IS NULL OR slot_end > slot_start),
    CHECK (status <> 'failed' OR failure_reason IS NOT NULL)
);
CREATE UNIQUE INDEX home_collection_visits_live_uq ON home_collection_visits (order_id) WHERE status NOT IN ('failed','cancelled');
CREATE INDEX home_collection_visits_day_idx ON home_collection_visits (company_id, scheduled_date, status);
CREATE INDEX home_collection_visits_phleb_idx ON home_collection_visits (phlebotomist_id, scheduled_date);
-- Actor columns must belong to the same company as the row (MATCH SIMPLE: NULL actor = no check).
ALTER TABLE orders ADD CONSTRAINT orders_created_by_user_fk FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id);
ALTER TABLE orders ADD CONSTRAINT orders_cancelled_by_user_fk FOREIGN KEY (company_id, cancelled_by) REFERENCES users (company_id, id);
ALTER TABLE samples ADD CONSTRAINT samples_collected_by_user_fk FOREIGN KEY (company_id, collected_by) REFERENCES users (company_id, id);
ALTER TABLE samples ADD CONSTRAINT samples_received_by_user_fk FOREIGN KEY (company_id, received_by) REFERENCES users (company_id, id);
ALTER TABLE home_collection_visits ADD CONSTRAINT home_collection_visits_phlebotomist_id_user_fk FOREIGN KEY (company_id, phlebotomist_id) REFERENCES users (company_id, id);
SQL);
    }

    public function down(): void
    {
        foreach (['home_collection_visits', 'sample_order_items', 'samples', 'order_items', 'orders'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table} CASCADE");
        }
    }
};
