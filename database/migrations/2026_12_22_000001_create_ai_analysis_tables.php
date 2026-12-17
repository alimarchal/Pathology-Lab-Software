<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// AI-assisted analysis of results (addendum section 17). Decision support only: nothing here ever writes to results/flags/status.
// Raw PostgreSQL DDL: composite tenant FKs, CHECKs, partial indexes. Everything sent to / received from a model is stored ENCRYPTED
// by the application (Laravel `encrypted` casts on the text columns); hashes and counters stay plain so budgets and reports are cheap SQL.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- One analysis = one request for one order (optionally one order line) with one de-identified input.
CREATE TABLE ai_analyses (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    branch_id uuid NOT NULL,
    order_id uuid NOT NULL,
    order_item_id uuid,
    requested_by uuid,
    source varchar(6) NOT NULL DEFAULT 'manual' CHECK (source IN ('manual','auto')),
    status varchar(8) NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','running','done','failed')),
    prompt_version varchar(40) NOT NULL,
    schema_version smallint NOT NULL,
    -- sha256 of the de-identified payload, and of payload + prompt + schema + provider list (idempotency key)
    payload_hash char(64) NOT NULL,
    input_hash char(64) NOT NULL,
    payload text,                       -- ENCRYPTED JSON envelope {sent: exactly what left the server (de-identified), index: ref->parameter, ordered: [test codes]}, kept for audit
    consent_snapshot jsonb NOT NULL,    -- {accepted_by, accepted_at, terms_version} at request time
    providers jsonb NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(providers) = 'array'),
    started_at timestamptz, finished_at timestamptz,
    latency_ms integer CHECK (latency_ms >= 0),
    tokens_in integer NOT NULL DEFAULT 0 CHECK (tokens_in >= 0),
    tokens_out integer NOT NULL DEFAULT 0 CHECK (tokens_out >= 0),
    cost_estimate numeric(12,6) NOT NULL DEFAULT 0 CHECK (cost_estimate >= 0),
    summary_en text,                    -- ENCRYPTED  (addendum 17b: bilingual output)
    summary_ur text,                    -- ENCRYPTED  clinical Urdu, English terms inline; NULL when the Urdu quality guard hid it
    urdu_status varchar(11) CHECK (urdu_status IN ('ok','regenerated','hidden','not_requested')),
    doctor_note_en text,                -- ENCRYPTED  3-5 line note composed by the engine from the consolidated result
    doctor_note_ur text,                -- ENCRYPTED
    urgency_text text,                  -- ENCRYPTED JSON {en, ur}
    interpretations text,               -- ENCRYPTED JSON (ranked possible interpretations, each {rank,text_en,text_ur,...})
    also_consider text,                 -- ENCRYPTED JSON [{en, ur}]  other possibilities, interfering factors
    could_be_wrong text,                -- ENCRYPTED JSON [{en, ur}]  limitations, disagreement, low confidence
    urgency varchar(8) CHECK (urgency IN ('routine','soon','urgent','critical')),
    followup_tests jsonb,               -- [{code,name,reason_en,reason_ur}] validated against the company's catalogue
    confidence_score numeric(4,3) CHECK (confidence_score BETWEEN 0 AND 1),
    confidence_label varchar(6) CHECK (confidence_label IN ('high','medium','low')),
    confidence_breakdown jsonb,
    models_disagree boolean NOT NULL DEFAULT false,
    error varchar(500),
    review_decision varchar(8) CHECK (review_decision IN ('accepted','edited','rejected')),
    reviewed_by uuid, reviewed_at timestamptz,
    reviewed_text text,                 -- ENCRYPTED: the clinician's edited wording (English)
    reviewed_text_ur text,              -- ENCRYPTED: edited Urdu wording
    review_note varchar(500),
    printed_on_report boolean NOT NULL DEFAULT false,
    patient_summary text,               -- ENCRYPTED plain-language text for the patient
    patient_summary_lang varchar(5),
    patient_summary_by uuid,
    patient_summary_approved_by uuid, patient_summary_approved_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    FOREIGN KEY (company_id, order_id) REFERENCES orders (company_id, id),
    FOREIGN KEY (company_id, order_item_id) REFERENCES order_items (company_id, id),
    FOREIGN KEY (company_id, requested_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, reviewed_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, patient_summary_by) REFERENCES users (company_id, id),
    FOREIGN KEY (company_id, patient_summary_approved_by) REFERENCES users (company_id, id),
    CHECK (review_decision IS NULL OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL)),
    CHECK (review_decision IS DISTINCT FROM 'edited' OR reviewed_text IS NOT NULL),
    CHECK (NOT printed_on_report OR review_decision IN ('accepted','edited')),
    CHECK (patient_summary_approved_at IS NULL OR (patient_summary IS NOT NULL AND patient_summary_approved_by IS NOT NULL))
);
-- the same input is never analysed (and billed) twice, unless the earlier attempt failed or a reviewer rejected it
CREATE UNIQUE INDEX ai_analyses_input_uq ON ai_analyses (company_id, order_id, input_hash) WHERE status <> 'failed' AND review_decision IS DISTINCT FROM 'rejected';
CREATE INDEX ai_analyses_order_idx ON ai_analyses (company_id, order_id, created_at DESC);
CREATE INDEX ai_analyses_item_idx ON ai_analyses (company_id, order_item_id) WHERE order_item_id IS NOT NULL;
CREATE INDEX ai_analyses_open_idx ON ai_analyses (company_id, status, created_at) WHERE status IN ('queued','running');
CREATE INDEX ai_analyses_usage_idx ON ai_analyses (company_id, created_at DESC);
CREATE INDEX ai_analyses_review_idx ON ai_analyses (company_id, review_decision, created_at DESC) WHERE status = 'done';
CREATE INDEX ai_analyses_branch_idx ON ai_analyses (company_id, branch_id);
CREATE INDEX ai_analyses_requested_by_idx ON ai_analyses (requested_by) WHERE requested_by IS NOT NULL;
CREATE INDEX ai_analyses_reviewed_by_idx ON ai_analyses (reviewed_by) WHERE reviewed_by IS NOT NULL;

-- One row per provider/model call chain (initial call + at most one repair retry are counted inside the row).
CREATE TABLE ai_analysis_runs (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    analysis_id uuid NOT NULL,
    provider varchar(20) NOT NULL,
    model varchar(120) NOT NULL,
    purpose varchar(16) NOT NULL DEFAULT 'analysis' CHECK (purpose IN ('analysis','patient_summary')),
    raw_output text,                    -- ENCRYPTED provider output (JSON text)
    parsed_ok boolean NOT NULL DEFAULT false,
    repaired boolean NOT NULL DEFAULT false,
    refused boolean NOT NULL DEFAULT false,
    attempts smallint NOT NULL DEFAULT 1 CHECK (attempts >= 1),
    tokens_in integer NOT NULL DEFAULT 0 CHECK (tokens_in >= 0),
    tokens_out integer NOT NULL DEFAULT 0 CHECK (tokens_out >= 0),
    latency_ms integer CHECK (latency_ms >= 0),
    cost_estimate numeric(12,6) NOT NULL DEFAULT 0 CHECK (cost_estimate >= 0),
    error varchar(500),
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, analysis_id) REFERENCES ai_analyses (company_id, id) ON DELETE CASCADE
);
CREATE INDEX ai_analysis_runs_analysis_idx ON ai_analysis_runs (company_id, analysis_id);
CREATE INDEX ai_analysis_runs_usage_idx ON ai_analysis_runs (company_id, created_at DESC) INCLUDE (provider, tokens_in, tokens_out, cost_estimate);

-- Consolidated findings (after ensemble merge + rule cross-check), each with its confidence parts.
CREATE TABLE ai_analysis_findings (
    id uuid PRIMARY KEY,
    company_id uuid NOT NULL REFERENCES companies (id),
    analysis_id uuid NOT NULL,
    parameter_id uuid,
    parameter_code varchar(30),
    finding_key varchar(160) NOT NULL,  -- normalised: PARAMETER|direction  (or -|cluster for interpretation-only findings)
    direction varchar(14) NOT NULL CHECK (direction IN ('low','high','critical_low','critical_high','abnormal','normal')),
    cluster varchar(40),
    finding_text text NOT NULL,         -- ENCRYPTED (English)
    finding_text_ur text,               -- ENCRYPTED
    evidence text,                      -- ENCRYPTED
    urgency varchar(8) NOT NULL DEFAULT 'routine' CHECK (urgency IN ('routine','soon','urgent','critical')),
    models_agreeing smallint NOT NULL DEFAULT 1 CHECK (models_agreeing >= 0),
    models_total smallint NOT NULL DEFAULT 1 CHECK (models_total >= 0),
    agreement numeric(4,3) CHECK (agreement BETWEEN 0 AND 1),
    rule_check varchar(9) NOT NULL DEFAULT 'neutral' CHECK (rule_check IN ('agrees','disagrees','neutral')),
    model_certainty numeric(4,3) CHECK (model_certainty BETWEEN 0 AND 1),
    confidence numeric(4,3) NOT NULL CHECK (confidence BETWEEN 0 AND 1),
    confidence_label varchar(6) NOT NULL CHECK (confidence_label IN ('high','medium','low')),
    confidence_breakdown jsonb NOT NULL DEFAULT '{}'::jsonb,
    models_disagree boolean NOT NULL DEFAULT false,
    followup_codes jsonb NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(followup_codes) = 'array'),
    sort_order integer NOT NULL DEFAULT 0,
    created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (company_id, id),
    FOREIGN KEY (company_id, analysis_id) REFERENCES ai_analyses (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, parameter_id) REFERENCES test_parameters (company_id, id)
);
CREATE INDEX ai_analysis_findings_analysis_idx ON ai_analysis_findings (company_id, analysis_id, sort_order);
CREATE INDEX ai_analysis_findings_parameter_idx ON ai_analysis_findings (company_id, parameter_id) WHERE parameter_id IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        foreach (['ai_analysis_findings', 'ai_analysis_runs', 'ai_analyses'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table} CASCADE");
        }
    }
};
