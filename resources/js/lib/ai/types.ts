/** Shapes of docs/api/ai-contracts.md. Detail-only fields are optional because list rows use the short shape. */
export type Urgency = 'routine' | 'soon' | 'urgent' | 'critical';
export type ConfidenceLabel = 'high' | 'medium' | 'low';
export type AnalysisStatus = 'queued' | 'running' | 'done' | 'failed';
export type ReviewDecision = 'accepted' | 'edited' | 'rejected';
export type Lang = 'en' | 'ur';
export type LanguageSetting = 'both' | 'en' | 'ur';

export interface Pair {
    en: string;
    ur: string | null;
}

export interface AiWarningData {
    version: number;
    en: string;
    ur: string;
    pending: { en: string; ur: string };
    dir: { en: 'ltr'; ur: 'rtl' };
    removable: false;
}

export interface Confidence {
    score: number;
    percent: number;
    label: ConfidenceLabel;
    models_disagree: boolean;
}

export interface AiFinding {
    id: string;
    parameter_id: string | null;
    parameter_code: string | null;
    direction: string;
    cluster: string;
    urgency: Urgency;
    text: Pair;
    evidence: string | null;
    confidence: { score: number; percent: number; label: ConfidenceLabel; why: string[] };
    agreement: { models_agreeing: number; models_total: number; value: number; models_disagree: boolean };
    rule_check: 'agrees' | 'disagrees' | 'neutral';
    followup_codes: string[] | null;
}

export interface AiRun {
    provider: string;
    model: string;
    purpose: string;
    parsed_ok: boolean;
    repaired: boolean;
    refused: boolean;
    tokens_in: number;
    tokens_out: number;
    latency_ms: number;
    error: string | null;
}

export interface FollowupTest {
    code: string;
    name: string;
    reason_en: string | null;
    reason_ur: string | null;
}

export interface Interpretation {
    rank: number;
    text_en: string;
    text_ur: string | null;
    codes: string[];
}

export interface AiReview {
    decision: ReviewDecision;
    by: string | null;
    at: string | null;
    text_en: string | null;
    text_ur: string | null;
    note: string | null;
}

export interface ConfidenceBreakdown {
    formula?: string;
    models_ok?: number;
    single_model?: boolean;
    models_disagree?: boolean;
    rule_disagreements?: number;
    missed_flags?: Array<{ code: string; flag: string }>;
    caps?: string[];
    patterns_fired?: string[];
}

export interface AiAnalysis {
    id: string;
    order_id: string;
    order_item_id: string | null;
    specialist?: { en: string; ur: string } | null;
    order_no?: string | null;
    status: AnalysisStatus;
    source: 'manual' | 'auto';
    created_at: string | null;
    finished_at: string | null;
    error: string | null;
    pending_review: boolean;
    label: { en: string; ur: string } | null;
    review_decision: ReviewDecision | null;
    printed_on_report: boolean;
    print_language?: string | null;
    confidence: Confidence | null;
    urgency: Urgency;
    doctor_note?: Pair;
    // detail
    providers?: Array<{ provider: string; model: string }>;
    summary?: Pair;
    urdu?: { status: 'ok' | 'regenerated' | 'hidden'; hidden: boolean };
    urgency_text?: { en: string; ur: string | null } | null;
    interpretations?: Interpretation[];
    also_consider?: Pair[];
    could_be_wrong?: Pair[];
    followup_tests?: FollowupTest[];
    confidence_breakdown?: ConfidenceBreakdown | null;
    findings?: AiFinding[];
    review?: AiReview | null;
    usage?: { tokens_in: number; tokens_out: number; cost_estimate: number; latency_ms: number };
    runs?: AiRun[];
    /** Plain-language note for the patient; `approved` = visible to the patient. */
    patient_summary?: { text: string; language: Lang; approved: boolean; approved_at: string | null } | null;
}

export type AiState = 'platform_off' | 'off' | 'consent_missing' | 'no_models' | 'ready';

export interface OrderAiPayload {
    order_id: string;
    tests?: { id: string; name: string }[];
    analyses: AiAnalysis[];
    ai_warning: AiWarningData;
    can: { request: boolean; review: boolean };
    ai: { active: boolean; languages: Lang[]; print_language?: string; ready: boolean; state: AiState };
}

export interface ProviderInfo {
    name: string;
    label: string;
    default_model: string;
    configured: boolean;
    key_source: 'env' | 'company' | 'none';
}

export interface AiSettingsView {
    platform_enabled: boolean;
    enabled: boolean;
    active: boolean;
    consent: { accepted_by: string | null; accepted_at: string | null; terms_version: string | null; current: boolean; required_terms_version: string };
    use_recommended_models: boolean;
    language: LanguageSetting;
    monthly_budget_usd: number;
    advanced: {
        providers: Array<{ provider: string; model: string | null }>;
        ensemble_size: number;
        rate_per_hour: number;
        allowed_departments: string[] | null;
        auto_on_entered: boolean;
        custom: { base_url: string | null; model: string | null };
        available_providers: ProviderInfo[];
    };
    effective_models: Array<{ provider: string; model: string; key_source: string }>;
}

export interface AiUsage {
    month: string;
    analyses: { total: number; done: number; failed: number };
    calls: number;
    tokens_in: number;
    tokens_out: number;
    cost_estimate_usd: number;
    monthly_budget_usd: number;
    budget_used_percent: number | null;
    by_provider: Array<{ provider: string; model: string; calls: number; ok_calls: number; tokens_in: number; tokens_out: number; cost_estimate: number }>;
    note: string;
}

/** Fixed bilingual warning (mirror of App\Support\Ai\AiWarning). The UI renders the server copy when present and this one otherwise: never hidden, never configurable. */
export const FIXED_WARNING: AiWarningData = {
    version: 1,
    en: 'This analysis was prepared by artificial intelligence and may be wrong. It is not a diagnosis. For a complete diagnosis and treatment, please show this report to a qualified doctor.',
    ur: 'یہ تجزیہ مصنوعی ذہانت نے تیار کیا ہے اور غلط بھی ہو سکتا ہے۔ یہ تشخیص نہیں ہے۔ مکمل تشخیص اور علاج کے لیے یہ رپورٹ اپنے مستند ڈاکٹر کو ضرور دکھائیں۔',
    pending: { en: 'AI-generated, pending doctor review', ur: 'مصنوعی ذہانت سے تیار کردہ، ڈاکٹر کے جائزے کا منتظر' },
    dir: { en: 'ltr', ur: 'rtl' },
    removable: false,
};
