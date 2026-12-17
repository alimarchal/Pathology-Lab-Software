<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw PostgreSQL DDL (composite tenant FKs, CHECKs, partial indexes). Each migration is one transaction.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Dashboard read model: one small row per branch and day, REFRESHED by a scheduled job (App\Jobs\RefreshDailyStats) from the
-- source tables; dashboards never aggregate orders/results/payments live. These are derived caches (not a source of truth):
-- they can be truncated and rebuilt at any time with `php artisan lab:refresh-stats --days=N`.
-- Days are computed in the company's timezone. Money columns follow the invoice model: net = subtotal - discount.
CREATE TABLE daily_branch_stats (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    stat_date date NOT NULL,
    orders_count integer NOT NULL DEFAULT 0 CHECK (orders_count >= 0),
    orders_cancelled integer NOT NULL DEFAULT 0 CHECK (orders_cancelled >= 0),
    patients_registered integer NOT NULL DEFAULT 0 CHECK (patients_registered >= 0),
    tests_ordered integer NOT NULL DEFAULT 0 CHECK (tests_ordered >= 0),
    reports_released integer NOT NULL DEFAULT 0 CHECK (reports_released >= 0),
    critical_results integer NOT NULL DEFAULT 0 CHECK (critical_results >= 0),
    invoices_issued integer NOT NULL DEFAULT 0 CHECK (invoices_issued >= 0),
    gross_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (gross_amount >= 0),
    discount_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (discount_amount >= 0),
    net_amount numeric(14,2) NOT NULL DEFAULT 0,
    collected_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (collected_amount >= 0),
    refunded_amount numeric(14,2) NOT NULL DEFAULT 0 CHECK (refunded_amount >= 0),
    refreshed_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id)
);
CREATE UNIQUE INDEX daily_branch_stats_scope_uq ON daily_branch_stats (company_id, branch_id, stat_date);
CREATE INDEX daily_branch_stats_date_idx ON daily_branch_stats (company_id, stat_date DESC);

-- Per department and day (cohort = the day the order was placed): workload, turnaround and revenue of test lines.
CREATE TABLE daily_department_stats (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    department_id uuid NOT NULL,
    stat_date date NOT NULL,
    items_ordered integer NOT NULL DEFAULT 0 CHECK (items_ordered >= 0),
    items_resulted integer NOT NULL DEFAULT 0 CHECK (items_resulted >= 0),
    items_approved integer NOT NULL DEFAULT 0 CHECK (items_approved >= 0),
    avg_tat_minutes numeric(10,1) CHECK (avg_tat_minutes >= 0),
    tat_breaches integer NOT NULL DEFAULT 0 CHECK (tat_breaches >= 0),
    revenue numeric(14,2) NOT NULL DEFAULT 0 CHECK (revenue >= 0),
    refreshed_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, department_id) REFERENCES departments (company_id, id)
);
CREATE UNIQUE INDEX daily_department_stats_scope_uq ON daily_department_stats (company_id, branch_id, department_id, stat_date);
CREATE INDEX daily_department_stats_date_idx ON daily_department_stats (company_id, stat_date DESC);
CREATE INDEX daily_department_stats_department_idx ON daily_department_stats (company_id, department_id);
SQL);
    }

    public function down(): void
    {
        foreach (['daily_department_stats', 'daily_branch_stats'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table} CASCADE");
        }
    }
};
