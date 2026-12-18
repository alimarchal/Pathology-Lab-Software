export type StepKey = 'welcome' | 'terms' | 'requirements' | 'database' | 'install' | 'company' | 'branding' | 'integrations' | 'finish';
export type Status = 'pass' | 'warn' | 'fail';
export type TaskStatus = 'pending' | 'running' | 'done' | 'warning' | 'failed' | 'skipped';

export interface Check {
    key: string;
    label: string;
    status: Status;
    detail: string;
    fix?: string | null;
    fixable?: string | null;
    command?: string | null;
    group?: string;
}

export interface Task {
    key: string;
    status: TaskStatus;
    message: string | null;
    ms: number | null;
    error: string | null;
}

export interface CompanyInfo {
    id: string;
    name: string;
    demo?: boolean;
    owner_name?: string;
    owner_email?: string;
    phone?: string;
    email?: string;
    address?: string;
    city?: string;
    country?: string;
    timezone?: string;
    currency?: string;
    short_code?: string | null;
    block_unreviewed_ranges?: boolean;
    legal_name?: string | null;
    ntn?: string | null;
    owner_phone?: string;
    branch_name?: string;
    branch_code?: string;
}

export interface Payload {
    csrf: string;
    locale: 'en' | 'ur';
    key_required: boolean;
    unlocked: boolean;
    steps: StepKey[];
    version: string;
    current: StepKey;
    done: StepKey[];
    terms?: { title: string; version: string; is_template: boolean; sections: { heading: string; body: string }[]; accepted: boolean; name: string };
    database?: { saved: { host: string; port: number; database: string; username: string; has_password: boolean } | null; defaults: { host: string; port: number; database: string; username: string }; server_version: string | null };
    options?: { demo: boolean; optimize: boolean | null; demo_available: boolean };
    tasks?: { infra: Task[]; provision: Task[]; finish: Task[] };
    company?: CompanyInfo | null;
    defaults?: { country: string; timezone: string; currency: string; branch_name: string; branch_code: string; password_min: number; timezones: string[]; block_unreviewed_ranges?: boolean };
    branding?: { skipped?: boolean; logo?: boolean; preset?: string; accent?: string } | null;
    integrations?: { storage: string; mail: string; whatsapp: string; ai: string };
    verification?: Check[] | null;
    environment?: { app_env: string; app_url: string | null; https: boolean; php: string; url: string };
}

export interface Summary {
    application: string;
    version: string;
    installed_at: string;
    company: { name: string | null; short_code: string | null; country: string | null; timezone: string | null; currency: string | null; branch: string };
    owner: { name: string | null; email: string | null; password: string };
    login_url: string;
    app_url: string;
    environment: string | null;
    database: { host: string | null; port: number | null; name: string | null; server: string | null };
    terms: { version: string; accepted_by: string; accepted_at: string } | null;
    integrations: Record<string, string>;
    demo: boolean;
    checks: Check[];
    next_steps: string[];
}

export interface RunResult {
    result: { tasks: Task[]; complete: boolean; failed: boolean; busy: boolean; ran: string | null };
    summary?: Summary;
    installed?: boolean;
}
