import { useEffect, useMemo, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import {
    Activity, Bot, Boxes, Building2, CalendarClock, ChevronRight, CircleDot, Cpu, DatabaseBackup, FileInput, FileSignature, FlaskConical, Hash, KeyRound, Layers, ListTree, LockKeyhole, MessageCircle, MessageSquareText,
    Package, Paintbrush, Search, ShieldCheck, ShieldPlus, SlidersHorizontal, Smartphone, Stethoscope, Tags, Upload, Users, Workflow, X, ScrollText, ToggleRight, FileText, Gauge, type LucideIcon,
} from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { EmptyState } from '@/components/ui';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { cn } from '@/lib/cn';

interface Group {
    key: string;
    items: Array<{ key: string; href: string }>;
}

const ICONS: Record<string, LucideIcon> = {
    users: Users, roles: KeyRound, branches: Building2, plan: Layers, audit: ScrollText, tests: FlaskConical, review: ShieldCheck, packages: Package, price_lists: Tags, range_import: Upload, signoff: FileSignature,
    narrative: MessageSquareText, workflow: Workflow, masters: ListTree, instruments: Cpu, sample_numbering: Hash, appointments: CalendarClock, insurance: ShieldPlus, branding: Paintbrush, report_extras: FileText,
    feedback: Stethoscope, ai: Bot, backups: DatabaseBackup, import: FileInput, features: ToggleRight, integrations: MessageCircle, sms: Smartphone, password: LockKeyhole, two_factor: ShieldCheck, qc: Gauge, inventory: Boxes, urdu_font: SlidersHorizontal, health: Activity,
};

const CHIP: Record<string, string> = {
    catalog: '#0a7aff', masters: '#34a853', reports: '#f59e0b', people: '#8e5cd9', ai: '#d64a7a', data: '#0f9d9a', integrations: '#4f5bd5', account: '#6b7280', store: '#e5602b',
};
const FALLBACK_CHIPS = ['#0a7aff', '#34a853', '#f59e0b', '#8e5cd9', '#0f9d9a', '#4f5bd5'];

/** iOS-style settings index: caption above ONE rounded grouped list per area, hairlines between rows, icon chips, search (press / to focus, Esc clears). */
export default function Settings({ groups }: { groups: Group[] }) {
    const { t } = useI18n();
    const [q, setQ] = useState('');
    const input = useRef<HTMLInputElement>(null);
    const needle = q.trim().toLowerCase();
    const label = (k: string) => t(`ad.settings.i.${k}` as MessageKey);
    const desc = (k: string) => t(`ad.settings.d.${k}` as MessageKey);
    const shown = useMemo(() => groups
        .map((g) => ({ ...g, items: g.items.filter((i) => needle === '' || label(i.key).toLowerCase().includes(needle) || desc(i.key).toLowerCase().includes(needle)) }))
        .filter((g) => g.items.length > 0), [groups, needle, t]); // eslint-disable-line react-hooks/exhaustive-deps
    const total = shown.reduce((a, g) => a + g.items.length, 0);

    // "/" focuses this page's search box (capture phase: the shell's "/" opens the palette, which we pre-empt here)
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            const el = e.target as HTMLElement | null;
            const typing = el !== null && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName));
            if (e.key === '/' && !e.metaKey && !e.ctrlKey && !e.altKey && !typing) { e.preventDefault(); e.stopPropagation(); input.current?.focus(); }
        };
        window.addEventListener('keydown', onKey, true);
        return () => window.removeEventListener('keydown', onKey, true);
    }, []);

    return (
        <AppLayout title={t('nav.i.settings')} wide>
            <div className="mx-auto flex max-w-[1400px] flex-col gap-6">
                <div className="mx-auto flex w-full max-w-xl flex-col items-center gap-2">
                    <div className="relative w-full" role="search">
                        <Search className="pointer-events-none absolute start-3.5 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
                        <input ref={input} type="search" value={q} onChange={(e) => setQ(e.target.value)} onKeyDown={(e) => { if (e.key === 'Escape') { setQ(''); input.current?.blur(); } }} aria-label={t('nd.hub.filter')} placeholder={`${t('nd.hub.filter')}  ( / )`} data-testid="hub-filter"
                            className="h-11 w-full rounded-xl bg-active ps-10 pe-10 text-[15px] text-ink placeholder:text-ink-3 focus:bg-surface focus:ring-2 focus:ring-[var(--accent)] focus:outline-none [&::-webkit-search-cancel-button]:appearance-none" />
                        {q !== '' ? <button type="button" onClick={() => setQ('')} aria-label={t('common.clear')} className="absolute end-2.5 top-1/2 grid size-6 -translate-y-1/2 place-items-center rounded-md text-ink-3 hover:bg-hover"><X className="size-3.5" aria-hidden /></button> : null}
                    </div>
                    {needle !== '' ? <p className="text-[12px] text-ink-3" role="status">{t('nd.hub.count', { n: total })}</p> : <p className="text-center text-[13px] text-ink-3">{t('ad.settings.intro')}</p>}
                </div>
                {shown.length === 0 ? <EmptyState icon={Search} title={t('nd.hub.none')} /> : null}
                <div className="columns-1 gap-x-8 md:columns-2 2xl:columns-3">
                    {shown.map((g, gi) => (
                        <section key={g.key} aria-labelledby={`set-g-${g.key}`} className="mb-6 break-inside-avoid">
                            <h2 id={`set-g-${g.key}`} className="mb-1.5 ps-4 text-[11px] font-semibold tracking-[0.12em] text-ink-3 uppercase">{t(`ad.settings.g.${g.key}` as MessageKey)}</h2>
                            <ul className="overflow-hidden rounded-2xl border border-line bg-surface shadow-[0_1px_2px_rgb(0_0_0/0.04)]">
                                {g.items.map((i, ii) => {
                                    const Icon = ICONS[i.key] ?? CircleDot;
                                    return (
                                        <li key={i.key} className={cn(ii > 0 && 'border-t border-line')}>
                                            <Link href={i.href} className="group flex items-center gap-3 px-4 py-2.5 transition hover:bg-hover active:bg-active focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-[var(--accent)]">
                                                <span className="grid size-[30px] shrink-0 place-items-center rounded-[7px] text-white" style={{ background: CHIP[g.key] ?? FALLBACK_CHIPS[gi % FALLBACK_CHIPS.length] }}><Icon className="size-[17px]" aria-hidden /></span>
                                                <span className="min-w-0 flex-1">
                                                    <span className="block truncate text-[15px] text-ink">{label(i.key)}</span>
                                                    <span className="block truncate text-[12px] text-ink-3" title={desc(i.key)}>{desc(i.key)}</span>
                                                </span>
                                                <ChevronRight className="size-4 shrink-0 text-ink-3 rtl:rotate-180" aria-hidden />
                                            </Link>
                                        </li>
                                    );
                                })}
                            </ul>
                        </section>
                    ))}
                </div>
            </div>
        </AppLayout>
    );
}
