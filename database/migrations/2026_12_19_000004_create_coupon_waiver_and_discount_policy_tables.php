<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw PostgreSQL DDL (composite tenant FKs, CHECKs, partial indexes). Each migration is one transaction.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- composite FK target for coupon_redemptions.discount_id
ALTER TABLE discounts ADD CONSTRAINT discounts_company_id_id_uq UNIQUE (company_id, id);

-- branch_id NULL = valid in every branch of the company. Free-item coupons name the test/package they give away.
CREATE TABLE coupons (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid,
    code varchar(40) NOT NULL CHECK (length(btrim(code)) > 0),
    name varchar(150) NOT NULL,
    kind varchar(12) NOT NULL CHECK (kind IN ('percent','flat','free_test','free_package')),
    value numeric(14,4) NOT NULL DEFAULT 0 CHECK (value >= 0),
    test_id uuid,
    package_id uuid,
    max_discount_amount numeric(14,2) CHECK (max_discount_amount > 0),
    min_invoice_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (min_invoice_amount >= 0),
    valid_from timestamptz,
    valid_to timestamptz,
    max_redemptions integer CHECK (max_redemptions > 0),
    max_per_patient integer CHECK (max_per_patient > 0),
    referrer_id uuid,
    corporate_client_id uuid,
    is_active boolean NOT NULL DEFAULT true,
    created_by uuid,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, test_id) REFERENCES tests (company_id, id),
    FOREIGN KEY (company_id, package_id) REFERENCES packages (company_id, id),
    FOREIGN KEY (company_id, referrer_id) REFERENCES referrers (company_id, id),
    FOREIGN KEY (company_id, corporate_client_id) REFERENCES corporate_clients (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    CHECK (valid_to IS NULL OR valid_from IS NULL OR valid_to >= valid_from),
    CHECK (kind <> 'percent' OR (value > 0 AND value <= 100)),
    CHECK (kind <> 'flat' OR value > 0),
    CHECK (kind <> 'free_test' OR (test_id IS NOT NULL AND package_id IS NULL)),
    CHECK (kind <> 'free_package' OR (package_id IS NOT NULL AND test_id IS NULL)),
    CHECK (kind IN ('free_test','free_package') OR (test_id IS NULL AND package_id IS NULL))
);
CREATE UNIQUE INDEX coupons_code_uq ON coupons (company_id, lower(code)) WHERE deleted_at IS NULL;
CREATE INDEX coupons_branch_idx ON coupons (company_id, branch_id) WHERE branch_id IS NOT NULL;
CREATE INDEX coupons_active_idx ON coupons (company_id, valid_to) WHERE is_active AND deleted_at IS NULL;
CREATE INDEX coupons_test_idx ON coupons (company_id, test_id) WHERE test_id IS NOT NULL;
CREATE INDEX coupons_package_idx ON coupons (company_id, package_id) WHERE package_id IS NOT NULL;
CREATE INDEX coupons_referrer_idx ON coupons (company_id, referrer_id) WHERE referrer_id IS NOT NULL;
CREATE INDEX coupons_corporate_idx ON coupons (company_id, corporate_client_id) WHERE corporate_client_id IS NOT NULL;
CREATE INDEX coupons_created_by_idx ON coupons (created_by) WHERE created_by IS NOT NULL;

-- Append-only ledger: a redemption is never edited; undoing one (invoice voided) inserts a 'reverse' row pointing at it.
-- Usage of a coupon = count(redeem) - count(reverse); per-patient limits use coupon_redemptions_patient_idx.
CREATE TABLE coupon_redemptions (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    coupon_id uuid NOT NULL,
    entry_type varchar(7) NOT NULL DEFAULT 'redeem' CHECK (entry_type IN ('redeem','reverse')),
    reverses_id uuid,
    invoice_id uuid NOT NULL,
    patient_id uuid,
    discount_id uuid,
    amount numeric(14,2) NOT NULL CHECK (amount >= 0),
    redeemed_by uuid NOT NULL,
    redeemed_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, coupon_id) REFERENCES coupons (company_id, id),
    FOREIGN KEY (company_id, reverses_id) REFERENCES coupon_redemptions (company_id, id),
    FOREIGN KEY (company_id, invoice_id) REFERENCES invoices (company_id, id),
    FOREIGN KEY (company_id, patient_id) REFERENCES patients (company_id, id),
    FOREIGN KEY (company_id, discount_id) REFERENCES discounts (company_id, id),
    FOREIGN KEY (company_id, redeemed_by) REFERENCES users (company_id, id),
    CHECK ((entry_type = 'reverse') = (reverses_id IS NOT NULL))
);
CREATE UNIQUE INDEX coupon_redemptions_one_reversal_uq ON coupon_redemptions (reverses_id) WHERE reverses_id IS NOT NULL;
CREATE INDEX coupon_redemptions_coupon_idx ON coupon_redemptions (company_id, coupon_id, redeemed_at DESC);
CREATE INDEX coupon_redemptions_patient_idx ON coupon_redemptions (company_id, coupon_id, patient_id) WHERE patient_id IS NOT NULL;
CREATE INDEX coupon_redemptions_invoice_idx ON coupon_redemptions (company_id, invoice_id);
CREATE INDEX coupon_redemptions_branch_idx ON coupon_redemptions (company_id, branch_id, redeemed_at DESC);
CREATE INDEX coupon_redemptions_discount_idx ON coupon_redemptions (company_id, discount_id) WHERE discount_id IS NOT NULL;
CREATE INDEX coupon_redemptions_redeemed_by_idx ON coupon_redemptions (redeemed_by);
CREATE TRIGGER coupon_redemptions_immutable BEFORE UPDATE OR DELETE ON coupon_redemptions FOR EACH ROW EXECUTE FUNCTION ledger_immutable();

-- Discount authority: how much a role (or holder of a permission) may give without approval. The service takes the HIGHEST
-- matching limit; anything above needs a user holding approval_permission (stock: discounts.approve). branch row overrides company row.
CREATE TABLE discount_policies (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid,
    scope_type varchar(10) NOT NULL CHECK (scope_type IN ('role','permission')),
    scope_name varchar(100) NOT NULL CHECK (length(btrim(scope_name)) > 0),
    max_percent numeric(5,2) NOT NULL CHECK (max_percent BETWEEN 0 AND 100),
    max_amount numeric(14,2) CHECK (max_amount >= 0),
    requires_reason boolean NOT NULL DEFAULT true,
    approval_permission varchar(60) NOT NULL DEFAULT 'discounts.approve' CHECK (approval_permission ~ '^[a-z_]+\.[a-z_]+$'),
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), deleted_at timestamptz,
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id)
);
CREATE UNIQUE INDEX discount_policies_scope_uq ON discount_policies (company_id, COALESCE(branch_id, '00000000-0000-0000-0000-000000000000'::uuid), scope_type, lower(scope_name)) WHERE deleted_at IS NULL;
CREATE INDEX discount_policies_branch_idx ON discount_policies (company_id, branch_id) WHERE branch_id IS NOT NULL;

-- "Free by pathologist / owner": always has a reason and an approver. Revoked, never deleted. The money effect is a discounts row
-- (source = 'waiver') so invoice totals, commission-on-net and reports need no special case.
CREATE TABLE waivers (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    branch_id uuid NOT NULL,
    invoice_id uuid NOT NULL,
    invoice_item_id uuid,
    category varchar(12) NOT NULL CHECK (category IN ('pathologist','owner','management','charity','staff','other')),
    amount numeric(14,2) NOT NULL CHECK (amount > 0),
    reason varchar(500) NOT NULL CHECK (length(btrim(reason)) > 0),
    requested_by uuid NOT NULL,
    approved_by uuid NOT NULL,
    approved_at timestamptz NOT NULL DEFAULT now(),
    revoked_by uuid,
    revoked_at timestamptz,
    revoke_reason varchar(500),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, invoice_id) REFERENCES invoices (company_id, id),
    FOREIGN KEY (company_id, invoice_item_id) REFERENCES invoice_items (company_id, id),
    FOREIGN KEY (company_id, requested_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, approved_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, revoked_by) REFERENCES users (company_id, id),
    CHECK (approved_by <> requested_by OR category = 'owner'),
    CHECK ((revoked_at IS NULL) = (revoked_by IS NULL)),
    CHECK (revoked_at IS NULL OR length(btrim(coalesce(revoke_reason, ''))) > 0)
);
CREATE INDEX waivers_invoice_idx ON waivers (company_id, invoice_id);
CREATE INDEX waivers_item_idx ON waivers (company_id, invoice_item_id) WHERE invoice_item_id IS NOT NULL;
CREATE INDEX waivers_branch_idx ON waivers (company_id, branch_id, approved_at DESC);
CREATE INDEX waivers_requested_by_idx ON waivers (requested_by);
CREATE INDEX waivers_approved_by_idx ON waivers (approved_by);
CREATE INDEX waivers_revoked_by_idx ON waivers (revoked_by) WHERE revoked_by IS NOT NULL;

-- Every discount says where it came from (typed by hand, a coupon, or a waiver).
ALTER TABLE discounts
    ADD COLUMN source varchar(6) NOT NULL DEFAULT 'manual' CHECK (source IN ('manual','coupon','waiver')),
    ADD COLUMN coupon_id uuid,
    ADD COLUMN waiver_id uuid,
    ADD CONSTRAINT discounts_coupon_fk FOREIGN KEY (company_id, coupon_id) REFERENCES coupons (company_id, id),
    ADD CONSTRAINT discounts_waiver_fk FOREIGN KEY (company_id, waiver_id) REFERENCES waivers (company_id, id),
    ADD CONSTRAINT discounts_source_chk CHECK ((source = 'coupon') = (coupon_id IS NOT NULL) AND (source = 'waiver') = (waiver_id IS NOT NULL));
CREATE INDEX discounts_coupon_idx ON discounts (company_id, coupon_id) WHERE coupon_id IS NOT NULL;
CREATE INDEX discounts_waiver_idx ON discounts (company_id, waiver_id) WHERE waiver_id IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS coupon_redemptions CASCADE;
ALTER TABLE discounts DROP CONSTRAINT IF EXISTS discounts_source_chk, DROP CONSTRAINT IF EXISTS discounts_coupon_fk, DROP CONSTRAINT IF EXISTS discounts_waiver_fk,
    DROP COLUMN IF EXISTS source, DROP COLUMN IF EXISTS coupon_id, DROP COLUMN IF EXISTS waiver_id;
DROP TABLE IF EXISTS waivers CASCADE;
DROP TABLE IF EXISTS discount_policies CASCADE;
DROP TABLE IF EXISTS coupons CASCADE;
ALTER TABLE discounts DROP CONSTRAINT IF EXISTS discounts_company_id_id_uq;
SQL);
    }
};
