/** Props the server shares with every Inertia page (HandleInertiaRequests). See docs/api/access-contracts.md section 1. */
export interface AuthUser {
    id: string;
    name: string;
    email: string;
}

export interface BranchRef {
    id: string;
    code: string;
    name: string;
    is_main?: boolean;
}

export interface CompanyRef {
    id: string;
    name: string;
    currency: string;
    timezone: string;
    locale: string;
}

export interface AuthProps {
    user: AuthUser;
    company: CompanyRef | null;
    acting_company: boolean;
    roles: string[];
    /** EFFECTIVE permissions: role + grants - denies - modules outside the plan. */
    permissions: string[];
    must_change_password: boolean;
    limits: { discount_limit_percent: number | null; cash_shift_rule: string | null };
    branch: { current: BranchRef | null; available: BranchRef[] };
}

export interface FlashProps {
    success?: string | null;
    error?: string | null;
    /** One-time secrets: show once, never persist. */
    temp_password?: string | null;
    two_factor?: { secret: string; uri: string; qr?: string } | null;
    recovery_codes?: string[] | null;
}

export interface NavItem {
    key: string;
    label: string;
    href: string;
    route: string;
    group: string;
    /** Small count shown on the entry (e.g. tubes waiting on Transfers). */
    badge?: number;
}

export interface NavProps {
    landing: { key: string; label: string; route: string; href: string };
    items: NavItem[];
    /** Settings hub cards the user may open (key = hub item key, label via `ad.settings.i.<key>`). */
    hub?: Array<{ key: string; items: Array<{ key: string; href: string }> }>;
    modules: string[];
    cards: string[];
}

export interface SharedProps {
    app: { name: string };
    auth: AuthProps | null;
    flash: FlashProps | null;
    nav: NavProps | null;
    /** Owner-switchable features and integrations that are really on for this company (whatsapp, ai, coupons, referrers, ...). */
    features?: Record<string, boolean>;
    [key: string]: unknown;
}

/** Laravel paginator envelope (`->paginate()` JSON). */
export interface PageMeta {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

export interface Paginated<T> extends PageMeta {
    data: T[];
}
