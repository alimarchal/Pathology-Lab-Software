import {
    Boxes, Building2, CircleDot, Cpu, Gauge, ListTree, Paintbrush, CreditCard, FileText, FlaskConical, KeyRound, LayoutDashboard, ListChecks, Microscope, Settings, ShieldCheck, TestTubes, Users,
    type LucideIcon,
} from 'lucide-react';
import type { MessageKey } from '@/lib/i18n';

/** Icons are a UI concern; the server only sends keys. Unknown keys fall back to a dot. */
const ICONS: Record<string, LucideIcon> = {
    dashboard: LayoutDashboard,
    patients: Users,
    orders: ListChecks,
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
};

export function navIcon(key: string): LucideIcon {
    return ICONS[key] ?? CircleDot;
}

/** Display order of server groups. Unknown groups are appended in server order. */
export const GROUP_ORDER: ReadonlyArray<string> = ['main', 'front_desk', 'lab', 'finance', 'store', 'setup', 'admin', 'portal'];

const GROUP_LABELS: Record<string, MessageKey> = {
    front_desk: 'nav.group.front_desk', lab: 'nav.group.lab', finance: 'nav.group.finance', store: 'nav.group.store', setup: 'nav.group.setup',
    admin: 'nav.group.admin', portal: 'nav.group.portal',
};

export function groupLabelKey(group: string): MessageKey | null {
    return GROUP_LABELS[group] ?? null;
}

const KEY_LABELS: Record<string, MessageKey> = {
    dashboard: 'nav.dashboard', patients: 'nav.patients', orders: 'nav.orders', samples: 'nav.samples', results: 'nav.results', reports: 'nav.reports',
    billing: 'nav.billing', inventory: 'nav.inventory', catalog: 'nav.catalog', settings: 'nav.settings', 'access.users': 'nav.users', 'access.roles': 'nav.roles',
    'access.branches': 'nav.branches', portal: 'nav.portal', qc: 'nav.qc', masters: 'nav.masters', instruments: 'nav.instruments', branding: 'nav.branding',
};

/** Translated label for a server nav key, falling back to the server's own (English) label. */
export function navLabelKey(key: string): MessageKey | null {
    return KEY_LABELS[key] ?? null;
}
