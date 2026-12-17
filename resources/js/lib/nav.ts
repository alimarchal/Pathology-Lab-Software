import {
    Boxes, Building2, CalendarCheck, CircleDot, Cpu, Gauge, ListTree, Paintbrush, Sparkles, CreditCard, FileText, FlaskConical, KeyRound, LayoutDashboard, ListChecks, Microscope, Settings, ShieldCheck, TestTubes, Users,
    BookOpen, Landmark, Scale, BookText, CalendarRange, FileBarChart,
    type LucideIcon,
} from 'lucide-react';
import type { MessageKey } from '@/lib/i18n';

/** Icons are a UI concern; the server only sends keys. Unknown keys fall back to a dot. */
const ICONS: Record<string, LucideIcon> = {
    dashboard: LayoutDashboard,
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
};

export function navIcon(key: string): LucideIcon {
    return ICONS[key] ?? CircleDot;
}

/** Display order of server groups. Unknown groups are appended in server order. */
export const GROUP_ORDER: ReadonlyArray<string> = ['main', 'front_desk', 'lab', 'finance', 'accounting', 'store', 'insights', 'setup', 'admin', 'portal'];

const GROUP_LABELS: Record<string, MessageKey> = {
    front_desk: 'nav.group.front_desk', lab: 'nav.group.lab', finance: 'nav.group.finance', accounting: 'nav.group.accounting', store: 'nav.group.store', setup: 'nav.group.setup',
    admin: 'nav.group.admin', portal: 'nav.group.portal', insights: 'nav.group.insights',
};

export function groupLabelKey(group: string): MessageKey | null {
    return GROUP_LABELS[group] ?? null;
}

const KEY_LABELS: Record<string, MessageKey> = {
    dashboard: 'nav.dashboard', patients: 'nav.patients', orders: 'nav.orders', appointments: 'nav.appointments', samples: 'nav.samples', results: 'nav.results', reports: 'nav.reports',
    billing: 'nav.billing', inventory: 'nav.inventory', catalog: 'nav.catalog', settings: 'nav.settings', 'access.users': 'nav.users', 'access.roles': 'nav.roles',
    'access.branches': 'nav.branches', portal: 'nav.portal', qc: 'nav.qc', masters: 'nav.masters', instruments: 'nav.instruments', branding: 'nav.branding', ai: 'nav.ai',
    accounting: 'acc.nav.overview', 'books.journal': 'acc.nav.journal', 'books.ledger': 'acc.nav.ledger', 'books.reports': 'acc.nav.reports', 'books.accounts': 'acc.nav.accounts', 'books.periods': 'acc.nav.periods', 'books.banks': 'acc.nav.banks',
};

/** Translated label for a server nav key, falling back to the server's own (English) label. */
export function navLabelKey(key: string): MessageKey | null {
    return KEY_LABELS[key] ?? null;
}
