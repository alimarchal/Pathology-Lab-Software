import {
    Boxes, Building2, CalendarCheck, CircleDot, Cpu, Gauge, ListTree, Paintbrush, Sparkles, CreditCard, FileText, FlaskConical, KeyRound, LayoutDashboard, ListChecks, Microscope, Settings, ShieldCheck, TestTubes, Users,
    BookOpen, Landmark, Scale, BookText, CalendarRange, FileBarChart, PackagePlus, Truck, Bell, Wallet, Percent, TicketPercent, CalendarX2, ClipboardCheck, Plus, HandCoins,
    ShieldPlus, Building2 as InsurerIcon, ClipboardList, FileStack, Send as SendIcon, Banknote, BarChart3,
    type LucideIcon,
} from 'lucide-react';
import type { MessageKey } from '@/lib/i18n';

/** Icons are a UI concern; the server only sends keys. Unknown keys fall back to a dot. */
const ICONS: Record<string, LucideIcon> = {
    dashboard: LayoutDashboard,
    mis: BarChart3,
    patients: Users,
    orders: ListChecks,
    appointments: CalendarCheck,
    samples: TestTubes,
    results: Microscope,
    reports: FileText,
    billing: CreditCard,
    inventory: Boxes,
    catalog: FlaskConical,
    settings: Settings,
    'access.users': ShieldCheck,
    'access.roles': KeyRound,
    'access.branches': Building2,
    portal: FileText,
    qc: Gauge,
    masters: ListTree,
    instruments: Cpu,
    branding: Paintbrush,
    ai: Sparkles,
    accounting: Landmark,
    'books.journal': BookText,
    'books.ledger': BookOpen,
    'books.reports': FileBarChart,
    'books.accounts': Scale,
    'books.periods': CalendarRange,
    'books.banks': Landmark,
    new_order: Plus,
    approvals: ClipboardCheck,
    analyzer: Cpu,
    shifts: Wallet,
    day_close: CalendarX2,
    commissions: Percent,
    coupons: TicketPercent,
    money: HandCoins,
    purchase_orders: PackagePlus,
    suppliers: Truck,
    notifications: Bell,
    insurance: ShieldPlus,
    insurers: InsurerIcon,
    preauths: ClipboardList,
    claims: FileStack,
    submissions: SendIcon,
    remittances: Banknote,
    insurance_reports: BarChart3,
};

export function navIcon(key: string): LucideIcon {
    return ICONS[key] ?? CircleDot;
}

/** Display order of server groups. Unknown groups are appended in server order. */
export const GROUP_ORDER: ReadonlyArray<string> = ['overview', 'front_desk', 'lab', 'money', 'insurance', 'books', 'store', 'settings', 'portal'];

const GROUP_LABELS: Record<string, MessageKey> = {
    overview: 'nav.group.overview', front_desk: 'nav.group.front_desk', lab: 'nav.group.lab', money: 'nav.group.money', insurance: 'ins.nav.group', books: 'nav.group.books', store: 'nav.group.store',
    settings: 'nav.group.settings', portal: 'nav.group.portal',
};

export function groupLabelKey(group: string): MessageKey | null {
    return GROUP_LABELS[group] ?? null;
}

const KEY_LABELS: Record<string, MessageKey> = {
    new_order: 'nav.i.new_order', patients: 'nav.i.patients', orders: 'nav.i.orders', appointments: 'nav.i.appointments', samples: 'nav.i.samples', results: 'nav.i.results',
    approvals: 'nav.i.approvals', analyzer: 'nav.i.analyzer', reports: 'nav.i.reports', billing: 'nav.i.billing', shifts: 'nav.i.shifts',
    day_close: 'nav.i.day_close', commissions: 'nav.i.commissions', coupons: 'nav.i.coupons', money: 'fin.title', inventory: 'nav.i.inventory', purchase_orders: 'nav.i.purchase_orders',
    suppliers: 'nav.i.suppliers', qc: 'nav.i.qc', dashboard: 'nav.i.dashboard', ai: 'nav.i.ai', notifications: 'nav.i.notifications', settings: 'nav.i.settings', portal: 'nav.i.portal',
    insurance: 'ins.nav.dashboard', insurers: 'ins.nav.insurers', preauths: 'ins.nav.preauths', claims: 'ins.nav.claims', submissions: 'ins.sub.title', remittances: 'ins.nav.remittances', insurance_reports: 'ins.nav.reports',
    accounting: 'nav.i.books', 'books.journal': 'acc.nav.journal', 'books.ledger': 'acc.nav.ledger', 'books.reports': 'acc.nav.reports', 'books.accounts': 'acc.nav.accounts', 'books.periods': 'acc.nav.periods', 'books.banks': 'acc.nav.banks',
};

/** Translated label for a server nav key, falling back to the server's own (English) label. */
export function navLabelKey(key: string): MessageKey | null {
    return KEY_LABELS[key] ?? null;
}

export interface Crumb {
    label: string;
    href?: string;
}

/**
 * Breadcrumb for the current page, derived from the server nav (never hand-written per page): Settings pages read `Settings / <card>`, accounting
 * pages `Accounting / <screen>`. Other groups show none (the sidebar already says where you are). Detail pages append their own title.
 */
export function crumbsFor(
    path: string,
    nav: { items: ReadonlyArray<{ key: string; href: string; group: string }>; hub?: ReadonlyArray<{ key: string; items: ReadonlyArray<{ key: string; href: string }> }> } | null | undefined,
    t: (key: MessageKey) => string,
    title: string,
): Crumb[] {
    if (!nav) return [];
    const on = (href: string) => path === href || path.startsWith(`${href}/`);
    const settings = nav.items.find((i) => i.key === 'settings');
    const hubHit = (nav.hub ?? [])
        .flatMap((g) => g.items.map((i) => ({ ...i, group: g.key })))
        .filter((i) => on(i.href))
        .sort((a, b) => b.href.length - a.href.length)[0];
    if (hubHit && settings) {
        const label = t(`ad.settings.i.${hubHit.key}` as MessageKey);
        const out: Crumb[] = [{ label: t('nav.i.settings'), href: settings.href }, { label, href: path === hubHit.href ? undefined : hubHit.href }];
        if (path !== hubHit.href && title && title !== label) out.push({ label: title });
        return out;
    }
    const books = nav.items.find((i) => i.group === 'books' && on(i.href));
    if (books) {
        const out: Crumb[] = [{ label: t('nav.i.books'), href: path === books.href ? undefined : books.href }];
        if (path !== books.href && title) out.push({ label: title });
        return out.length > 1 ? out : [];
    }
    return [];
}

/** Sibling screens that belong to a sidebar entry although their address is not under it (tabs inside the same area). */
const ALSO_ACTIVE: Record<string, ReadonlyArray<string>> = {
    mis: ['/mis'],
    results: ['/results', '/worklist'],
    approvals: ['/approvals'],
    analyzer: ['/lab/analyzer'],
    accounting: ['/books', '/accounting'],
    samples: ['/samples', '/lab/samples'],
    ai: ['/ai'],
    coupons: ['/billing/discounts'],
    commissions: ['/billing/payouts'],
    billing: ['/billing/approvals'],
    money: ['/finance'],
    appointments: ['/appointments'],
    inventory: ['/inventory'],
    qc: ['/qc'],
    insurance: ['/insurance'],
    // every screen reachable from the Settings hub keeps Settings lit, including create / edit / show pages under it
    settings: ['/settings', '/access', '/audit', '/branding', '/feedback', '/masters', '/instruments', '/catalog', '/account', '/integrations', '/admin'],
};

/** Longest matching entry wins, so `/orders/create` lights New order and `/orders/123` lights Orders, never both. Sub-pages (create, edit, show) keep their parent lit by route pattern. */
export function isNavActive(item: { key: string; href: string }, all: ReadonlyArray<{ key: string; href: string }>, path: string, hubHrefs: ReadonlyArray<string> = []): boolean {
    const hits = (href: string) => path === href || path.startsWith(`${href}/`);
    const patterns = item.key === 'settings' ? [...(ALSO_ACTIVE.settings ?? []), ...hubHrefs] : ALSO_ACTIVE[item.key] ?? [];
    const own = hits(item.href) || patterns.some(hits);
    if (!own) return false;
    // another entry that matches the path with a longer href (or a longer pattern) is the better answer
    const best = (it: { key: string; href: string }): number => {
        const ps = it.key === 'settings' ? [...(ALSO_ACTIVE.settings ?? []), ...hubHrefs] : ALSO_ACTIVE[it.key] ?? [];
        return Math.max(hits(it.href) ? it.href.length : 0, ...ps.filter(hits).map((p) => p.length));
    };
    const mine = best(item);
    return !all.some((o) => o.key !== item.key && best(o) > mine);
}
