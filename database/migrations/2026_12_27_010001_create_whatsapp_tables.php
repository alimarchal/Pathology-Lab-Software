<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// WhatsApp Cloud API: per-company settings (template mapping, caps; NEVER secrets), the message log (outbound + inbound, PHI encrypted),
// opt-outs, and the webhook event ledger that makes Meta's retries idempotent. Raw PostgreSQL DDL, one transaction.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE whatsapp_settings (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    enabled boolean NOT NULL DEFAULT true,
    default_language varchar(2) NOT NULL DEFAULT 'en' CHECK (default_language IN ('en','ur')),
    daily_cap integer CHECK (daily_cap IS NULL OR daily_cap >= 0),
    -- non-secret Meta phone number id when this company has its own sender (routes inbound webhooks); NULL = the .env number
    phone_number_id varchar(40),
    -- {purpose: {name, en, ur}} : template name + the language code of its English / Urdu version
    templates jsonb NOT NULL DEFAULT '{}'::jsonb,
    last_check_at timestamptz,
    last_check jsonb,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id),
    UNIQUE (company_id, id)
);
CREATE INDEX whatsapp_settings_phone_idx ON whatsapp_settings (phone_number_id) WHERE phone_number_id IS NOT NULL;

CREATE TABLE whatsapp_messages (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid,
    direction varchar(3) NOT NULL DEFAULT 'out' CHECK (direction IN ('out','in')),
    purpose varchar(40) NOT NULL,
    kind varchar(10) NOT NULL DEFAULT 'template' CHECK (kind IN ('template','text','document','image')),
    -- HMAC of the E.164 number per company: lookups (opt-out, 24 h window, history) without storing or comparing plain numbers
    recipient_hash char(64) NOT NULL,
    recipient_masked varchar(40) NOT NULL,
    recipient_encrypted text,
    template_name varchar(120),
    language varchar(12),
    -- PHI (template variables, caption, inbound text excerpt): encrypted, never logged
    params_encrypted text,
    body_encrypted text,
    media_kind varchar(20),
    media_ref varchar(190),
    status varchar(10) NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','sent','delivered','read','failed','blocked','received')),
    provider_ref varchar(120),
    provider_status varchar(40),
    error_code varchar(20),
    error text,
    attempts smallint NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    next_retry_at timestamptz,
    sent_at timestamptz,
    delivered_at timestamptz,
    read_at timestamptz,
    failed_at timestamptz,
    related_type varchar(100),
    related_id uuid,
    notification_log_id uuid,
    idempotency_key varchar(100),
    created_by uuid,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, created_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, notification_log_id) REFERENCES notification_logs (company_id, id),
    UNIQUE (company_id, id)
);
CREATE UNIQUE INDEX whatsapp_messages_provider_ref_uq ON whatsapp_messages (company_id, provider_ref) WHERE provider_ref IS NOT NULL;
CREATE UNIQUE INDEX whatsapp_messages_idem_uq ON whatsapp_messages (company_id, idempotency_key) WHERE idempotency_key IS NOT NULL;
CREATE INDEX whatsapp_messages_recent_idx ON whatsapp_messages (company_id, created_at DESC);
CREATE INDEX whatsapp_messages_recipient_idx ON whatsapp_messages (company_id, recipient_hash, direction, created_at DESC);
CREATE INDEX whatsapp_messages_pending_idx ON whatsapp_messages (company_id, created_at) WHERE status = 'queued';
CREATE INDEX whatsapp_messages_related_idx ON whatsapp_messages (company_id, related_type, related_id) WHERE related_id IS NOT NULL;
CREATE INDEX whatsapp_messages_branch_idx ON whatsapp_messages (company_id, branch_id) WHERE branch_id IS NOT NULL;
CREATE INDEX whatsapp_messages_created_by_idx ON whatsapp_messages (created_by) WHERE created_by IS NOT NULL;
CREATE INDEX whatsapp_messages_notification_idx ON whatsapp_messages (company_id, notification_log_id) WHERE notification_log_id IS NOT NULL;

CREATE TABLE whatsapp_opt_outs (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    phone_hash char(64) NOT NULL,
    phone_masked varchar(40) NOT NULL,
    source varchar(20) NOT NULL DEFAULT 'inbound' CHECK (source IN ('inbound','staff')),
    opted_out_at timestamptz NOT NULL DEFAULT now(),
    resumed_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, phone_hash)
);

-- Platform-level (a webhook call names no company): only an opaque key, never a phone number or message text.
CREATE TABLE whatsapp_webhook_events (
    id uuid PRIMARY KEY,
    event_key char(64) NOT NULL UNIQUE,
    kind varchar(12) NOT NULL,
    provider_ref varchar(120),
    received_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX whatsapp_webhook_events_received_idx ON whatsapp_webhook_events (received_at);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS whatsapp_webhook_events, whatsapp_opt_outs, whatsapp_messages, whatsapp_settings CASCADE');
    }
};
