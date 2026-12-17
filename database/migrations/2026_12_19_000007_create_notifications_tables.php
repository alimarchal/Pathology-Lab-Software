<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw PostgreSQL DDL (composite tenant FKs, CHECKs, partial indexes). Each migration is one transaction.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Laravel database-channel notifications (stored layer of the notification design, works without any websocket).
-- Standard columns + company/branch. notifiable_id is uuid (users); the polymorphic target cannot carry an FK.
-- data is jsonb (Laravel's `array` cast reads/writes it unchanged). Payloads must never contain PHI beyond ids / order numbers.
-- Read-state queries hit the partial unread index only, so a badge count is one cheap index scan even with millions of rows.
CREATE TABLE notifications (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid,
    type varchar(255) NOT NULL,
    notifiable_type varchar(100) NOT NULL,
    notifiable_id uuid NOT NULL,
    data jsonb NOT NULL,
    read_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id)
);
CREATE INDEX notifications_unread_idx ON notifications (notifiable_id, created_at DESC) WHERE read_at IS NULL;
CREATE INDEX notifications_inbox_idx ON notifications (notifiable_id, created_at DESC);
CREATE INDEX notifications_company_idx ON notifications (company_id, created_at DESC);
CREATE INDEX notifications_branch_idx ON notifications (company_id, branch_id) WHERE branch_id IS NOT NULL;
-- retention job prunes read rows by age
CREATE INDEX notifications_read_idx ON notifications (read_at) WHERE read_at IS NOT NULL;

-- Per-user choice of channel per event (event keys are defined in code, e.g. critical_result, report_approved, low_stock).
-- No row = the event default applies.
CREATE TABLE notification_preferences (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL,
    user_id uuid NOT NULL,
    event varchar(60) NOT NULL CHECK (event ~ '^[a-z0-9_.]+$'),
    channel varchar(10) NOT NULL CHECK (channel IN ('in_app','email','sms','whatsapp')),
    enabled boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, user_id) REFERENCES users (company_id, id) ON DELETE CASCADE
);
CREATE UNIQUE INDEX notification_preferences_uq ON notification_preferences (user_id, event, channel);
CREATE INDEX notification_preferences_company_idx ON notification_preferences (company_id, user_id);
SQL);
    }

    public function down(): void
    {
        foreach (['notification_preferences', 'notifications'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table} CASCADE");
        }
    }
};
