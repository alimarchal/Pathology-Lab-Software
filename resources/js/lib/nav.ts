import {
    CircleDollarSign, Printer, SlidersHorizontal, Stamp, History, Tags,
    Boxes, Building2, CalendarCheck, CircleDot, Cpu, Gauge, ListTree, Paintbrush, Sparkles, CreditCard, FileText, FlaskConical, LayoutDashboard, ListChecks, Microscope, Settings, ShieldCheck, TestTubes, Users,
    BookOpen, Landmark, Scale, BookText, CalendarRange, FileBarChart, PackagePlus, Truck, Bell, Wallet, Percent, TicketPercent, CalendarX2, ClipboardCheck, Plus, HandCoins,
    ShieldPlus, Building2 as InsurerIcon, ClipboardList, FileStack, Send as SendIcon, Banknote, BarChart3,
    type LucideIcon,
} from 'lucide-react';
import type { MessageKey } from '@/lib/i18n';
import type { NavItem } from '@/types/shared';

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
    dues: CircleDollarSign,
    money_approvals: ClipboardCheck,
    inventory: Boxes,
    catalog: FlaskConical,
    settings: SlidersHorizontal,
    's.general': Settings,
    's.users': Users,
    's.roles': ShieldCheck,
    's.branches': Building2,
    's.tests': FlaskConical,
    's.price_lists': Tags,
    's.results': Stamp,
    's.printing': Printer,
    's.branding': Paintbrush,
    's.audit': History,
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
export const GROUP_ORDER: ReadonlyArray<string> = ['overview', 'front_desk', 'lab', 'money', 'insurance', 'store', 'settings', 'portal'];

const GROUP_LABELS: Record<string, MessageKey> = {
    overview: 'nav.group.overview', front_desk: 'nav.group.front_desk', lab: 'nav.group.lab', money: 'nav.group.money', insurance: 'ins.nav.group', store: 'nav.group.store',
    settings: 'nav.group.settings', portal: 'nav.group.portal',
};

export function groupLabelKey(group: string): MessageKey | null {
    return GROUP_LABELS[group] ?? null;
}

const KEY_LABELS: Record<string, MessageKey> = {
    new_order: 'nav.i.new_order', patients: 'nav.i.patients', orders: 'nav.i.orders', appointments: 'nav.i.appointments', samples: 'nav.i.samples', results: 'nav.i.results',
    approvals: 'nav.i.approvals', analyzer: 'nav.i.analyzer', reports: 'nav.i.reports', billing: 'nav.i.billing', dues: 'nav.i.dues', money_approvals: 'nav.i.money_approvals', shifts: 'nav.i.shifts',
    day_close: 'nav.i.day_close', commissions: 'nav.i.commissions', coupons: 'nav.i.coupons', money: 'fin.title', inventory: 'nav.i.inventory', purchase_orders: 'nav.i.purchase_orders',
    suppliers: 'nav.i.suppliers', qc: 'nav.i.qc', dashboard: 'nav.i.dashboard', ai: 'nav.i.ai', notifications: 'nav.i.notifications', settings: 'nav.i.settings', portal: 'nav.i.portal',
    insurance: 'ins.nav.dashboard', insurers: 'ins.nav.insurers', preauths: 'ins.nav.preauths', claims: 'ins.nav.claims', submissions: 'ins.sub.title', remittances: 'ins.nav.remittances', insurance_reports: 'ins.nav.reports',
    's.general': 'nav.s.general', 's.users': 'nav.s.users', 's.roles': 'nav.s.roles', 's.branches': 'nav.s.branches', 's.tests': 'nav.s.tests', 's.price_lists': 'nav.s.price_lists', 's.results': 'nav.s.results', 's.printing': 'nav.s.printing', 's.branding': 'nav.s.branding', 's.audit': 'nav.s.audit',
    mis: 'nav.i.mis', accounting: 'nav.i.books', 'books.journal': 'acc.nav.journal', 'books.ledger': 'acc.nav.ledger', 'books.reports': 'acc.nav.reports', 'books.accounts': 'acc.nav.accounts', 'books.periods': 'acc.nav.periods', 'books.banks': 'acc.nav.banks',
};

/** Translated label for a server nav key, falling back to the server's own (English) label. */
export function navLabelKey(key: string): MessageKey | null {
    return KEY_LABELS[key] ?? null;
}

export interface Crumb {
    label: string;
    href?: string;
}

type NavProps = { items: ReadonlyArray<NavItem>; hub?: ReadonlyArray<{ key: string; items: ReadonlyArray<{ key: string; href: string }> }> };

/**
 * `Group > Screen > Page`, always derived from the server menu (never hand-written per page). A settings page without its own menu
 * entry reads `Settings & admin > All settings > <card>`.
 */
export function crumbsFor(path: string, nav: NavProps | null | undefined, t: (key: MessageKey) => string, title: string): Crumb[] {
    const item = nav ? ownNavItem(nav.items, path) : null;
    const on = (href: string) => path === href || path.startsWith(`${href}/`);
    const card = (nav?.hub ?? []).flatMap((g) => g.items).filter((i) => on(i.href)).sort((a, b) => b.href.length - a.href.length)[0];
    const out: Crumb[] = [];
    const add = (label: string, href?: string) => {
        if (label && out[out.length - 1]?.label !== label) out.push({ label, href });
    };
    const screen = (i: NavItem) => {
        const g = groupLabelKey(i.group);
        const k = navLabelKey(i.key);
        if (g) add(t(g));
        add(k ? t(k) : i.label, i.href);
    };
    if (item && (!card || item.href.length >= card.href.length)) screen(item);
    else if (card) {
        const settings = nav?.items.find((i) => i.key === 'settings');
        if (settings) screen(settings);
        add(t(`ad.settings.i.${card.key}` as MessageKey), card.href);
    }
    add(title);
    return out;
}

export interface NavGroup {
    key: string;
    items: NavItem[];
}

/** Server items in group order. */
export function groupNav(items: ReadonlyArray<NavItem>): NavGroup[] {
    const keys = [...new Set(items.map((i) => i.group))];
    const ordered = [...GROUP_ORDER.filter((g) => keys.includes(g)), ...keys.filter((g) => !GROUP_ORDER.includes(g))];
    return ordered.map((key) => ({ key, items: items.filter((i) => i.group === key) }));
}

/** The menu entry whose own address (or a sibling screen of it) holds this page. */
function ownNavItem(items: ReadonlyArray<NavItem>, path: string): NavItem | null {
    return items.find((i) => isNavActive(i, items, path)) ?? null;
}

/** The one entry to highlight for an address. A settings screen without an entry of its own (Masters, Instruments, Plan...) belongs to All settings. */
export function activeNavItem(nav: NavProps | null | undefined, url: string): NavItem | null {
    if (!nav) return null;
    const path = url.split(/[?#]/)[0] ?? url;
    const own = ownNavItem(nav.items, path);
    if (own) return own;
    const inHub = (nav.hub ?? []).some((g) => g.items.some((i) => path === i.href || path.startsWith(`${i.href}/`)));
    return inHub ? (nav.items.find((i) => i.key === 'settings') ?? null) : null;
}

const GROUP_ICONS: Record<string, LucideIcon> = {
    overview: LayoutDashboard, front_desk: ListChecks, lab: Microscope, money: CreditCard, insurance: ShieldPlus, store: Boxes, settings: Settings, portal: FileText,
};

export function groupIcon(g: NavGroup): LucideIcon {
    return GROUP_ICONS[g.key] ?? navIcon(g.items[0]?.key ?? '');
}

/** Sibling screens that belong to a sidebar entry although their address is not under it (tabs inside the same area). */
const ALSO_ACTIVE: Record<string, ReadonlyArray<string>> = {
    results: ['/results'],
    accounting: ['/books'],
    samples: ['/samples'],
    coupons: ['/billing/discounts'],
    commissions: ['/billing/payouts'],
    billing: ['/billing/approvals'],
    shifts: ['/billing/day-close'],
    appointments: ['/appointments'],
};

/** Pages whose address starts with another area: the result sheet is `/lab/orders/{order}/results`. */
const ALSO_ACTIVE_PATTERN: Record<string, RegExp> = {
    results: /^\/lab\/orders\/[^/]+\/results$/,
};

/** Longest matching address wins (the entry's own or an ALSO_ACTIVE one), so `/orders/create` lights New order and `/orders/123` lights Orders, never both. */
export function isNavActive(item: { key: string; href: string }, all: ReadonlyArray<{ key: string; href: string }>, path: string): boolean {
    const match = (i: { key: string; href: string }) => ALSO_ACTIVE_PATTERN[i.key]?.test(path) ? path.length : Math.max(0, ...[i.href, ...(ALSO_ACTIVE[i.key] ?? [])].filter((h) => path === h || path.startsWith(`${h}/`)).map((h) => h.length));
    const mine = match(item);
    return mine > 0 && !all.some((o) => o.key !== item.key && match(o) > mine);
}
