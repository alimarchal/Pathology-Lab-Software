import { useCallback, useEffect, useMemo, useState } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { BookOpen, Briefcase, ChevronDown, Coins, FlaskConical, LayoutDashboard, Search, Settings, ShieldPlus, Store, UserRound, X, type LucideIcon } from 'lucide-react';
import { BranchSwitcher } from '@/components/shell/BranchSwitcher';
import { UserMenu } from '@/components/shell/UserMenu';
import { GROUP_ORDER, groupLabelKey, isNavActive, navIcon, navLabelKey } from '@/lib/nav';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { cn } from '@/lib/cn';
import type { NavItem, SharedProps } from '@/types/shared';

function groupItems(items: ReadonlyArray<NavItem>): Array<{ group: string; items: NavItem[] }> {
    const map = new Map<string, NavItem[]>();
    for (const it of items) map.set(it.group, [...(map.get(it.group) ?? []), it]);
    const known = GROUP_ORDER.filter((g) => map.has(g));
    const extra = [...map.keys()].filter((g) => !GROUP_ORDER.includes(g));
    return [...known, ...extra].map((group) => ({ group, items: map.get(group) ?? [] }));
}

const GROUP_ICONS: Record<string, LucideIcon> = {
    overview: LayoutDashboard, front_desk: Briefcase, lab: FlaskConical, money: Coins, insurance: ShieldPlus, books: BookOpen, store: Store, settings: Settings, portal: UserRound,
};

type Manual = Record<string, boolean>;

const storageKey = (userId: string | number | undefined) => `lab.nav.groups.${userId ?? 'anon'}`;

function readManual(key: string): Manual {
    try {
        const raw = typeof window === 'undefined' ? null : window.localStorage.getItem(key);
        const parsed: unknown = raw ? JSON.parse(raw) : null;
        if (parsed === null || typeof parsed !== 'object' || Array.isArray(parsed)) return {};
        return Object.fromEntries(Object.entries(parsed).filter((e): e is [string, boolean] => typeof e[1] === 'boolean'));
    } catch {
        return {};
    }
}

/**
 * Which groups are open: the one holding the current page by default, otherwise what this person last chose (kept per user in localStorage).
 * Landing on a page inside a group they had collapsed opens it again, so the current page is never hidden.
 */
function useGroupState(userId: string | number | undefined, currentGroup: string | null) {
    const key = storageKey(userId);
    const [manual, setManual] = useState<Manual>(() => readManual(key));

    useEffect(() => {
        setManual(readManual(key));
    }, [key]);

    // Landing inside a group opens it and keeps it open afterwards; every other group stays as the person left it.
    useEffect(() => {
        if (currentGroup === null) return;
        setManual((m) => {
            if (m[currentGroup] === true) return m;
            const next = { ...m, [currentGroup]: true };
            try { window.localStorage.setItem(key, JSON.stringify(next)); } catch { /* storage unavailable: the choice just is not remembered */ }
            return next;
        });
    }, [currentGroup, key]);

    const isOpen = useCallback((group: string) => manual[group] ?? group === currentGroup, [manual, currentGroup]);
    const toggle = useCallback((group: string) => {
        setManual((m) => {
            const next = { ...m, [group]: !(m[group] ?? group === currentGroup) };
            try { window.localStorage.setItem(key, JSON.stringify(next)); } catch { /* not remembered */ }
            window.dispatchEvent(new CustomEvent('lab:pref', { detail: { sidebar: next } }));
            return next;
        });
    }, [currentGroup, key]);

    return { isOpen, toggle };
}

interface Tip { label: string; top: number; left: number }

/** Sidebar content: built ONLY from the server-shared `nav.items` (already filtered by effective permissions). */
export function SidebarContent({ rail, onNavigate }: { rail: boolean; onNavigate?: () => void }) {
    const { t } = useI18n();
    const { url, props } = usePage<SharedProps>();
    const items = props.nav?.items ?? [];
    const landing = props.nav?.landing.href ?? '/';
    const path = url.split('?')[0] ?? url;
    const hubHrefs = useMemo(() => (props.nav?.hub ?? []).flatMap((g) => g.items.map((i) => i.href)), [props.nav?.hub]);
    const groups = groupItems(items);
    const currentGroup = groups.find((g) => g.items.some((n) => isNavActive(n, items, path, hubHrefs)))?.group ?? null;
    const { isOpen, toggle } = useGroupState(props.auth?.user.id, currentGroup);
    const [q, setQ] = useState('');
    const [tip, setTip] = useState<Tip | null>(null);

    const labelOf = useCallback((n: NavItem): string => { const lk = navLabelKey(n.key); return lk ? t(lk) : n.label; }, [t]);
    const needle = q.trim().toLowerCase();
    const found = useMemo(() => (needle === '' ? [] : items.filter((n) => labelOf(n).toLowerCase().includes(needle) || (groupLabelKey(n.group) !== null && t(groupLabelKey(n.group) as MessageKey).toLowerCase().includes(needle)))), [needle, items, labelOf, t]);
    const searching = needle !== '' && !rail;

    const link = (n: NavItem) => {
        const Icon = navIcon(n.key);
        const label = labelOf(n);
        const active = isNavActive(n, items, path, hubHrefs);
        const badge = n.badge ?? 0;
        return (
            <Link
                key={n.key}
                href={n.href}
                data-nav-key={n.key}
                onClick={() => { setQ(''); onNavigate?.(); }}
                title={rail ? undefined : label}
                aria-label={rail ? (badge > 0 ? `${label}, ${t('nav.transfers.badge', { n: badge })}` : label) : undefined}
                aria-current={active ? 'page' : undefined}
                onMouseEnter={rail ? (e) => { const r = e.currentTarget.getBoundingClientRect(); setTip({ label, top: r.top + r.height / 2, left: document.dir === 'rtl' ? r.left - 8 : r.right + 8 }); } : undefined}
                onFocus={rail ? (e) => { const r = e.currentTarget.getBoundingClientRect(); setTip({ label, top: r.top + r.height / 2, left: document.dir === 'rtl' ? r.left - 8 : r.right + 8 }); } : undefined}
                onMouseLeave={rail ? () => setTip(null) : undefined}
                onBlur={rail ? () => setTip(null) : undefined}
                className={cn(
                    'relative flex h-9 items-center gap-3 rounded-lg px-2.5 text-[14px] transition-colors focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-[var(--accent)]',
                    rail && 'justify-center',
                    active ? 'bg-accent-soft font-semibold text-accent' : 'font-medium text-ink-2 hover:bg-hover hover:text-ink',
                )}
            >
                {active ? <span className="absolute inset-y-1.5 -start-px w-[3px] rounded-full bg-accent-solid" aria-hidden /> : null}
                <span className="relative shrink-0">
                    <Icon className={cn('size-[18px]', active && 'text-accent')} strokeWidth={active ? 2.2 : 1.8} aria-hidden />
                    {rail && badge > 0 ? <span className="absolute -top-1 -end-1.5 size-2.5 rounded-full bg-danger-solid ring-2 ring-[var(--sidebar)]" aria-hidden /> : null}
                </span>
                {rail ? null : <span className="min-w-0 flex-1 truncate">{label}</span>}
                {!rail && badge > 0 ? (
                    <span className="grid min-w-5 place-items-center rounded-full bg-danger-solid px-1.5 text-[11px] leading-5 font-semibold text-white tabular-nums" data-testid={`nav-badge-${n.key}`}>
                        <span aria-hidden>{badge > 99 ? '99+' : badge}</span>
                        <span className="sr-only">{t('nav.transfers.badge', { n: badge })}</span>
                    </span>
                ) : null}
            </Link>
        );
    };

    return (
        <>
            <Link href={landing} onClick={onNavigate} className={cn('mb-3 flex h-10 items-center gap-2.5 rounded-lg px-1.5 hover:bg-hover', rail && 'justify-center')} title={props.app.name}>
                <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-accent-solid text-sm font-semibold text-white">P</span>
                <span className={rail ? 'sr-only' : 'truncate text-[15px] font-semibold tracking-tight text-ink'}>{props.app.name}</span>
            </Link>

            <BranchSwitcher rail={rail} />

            {!rail ? (
                <div className="relative mb-2" role="search">
                    <Search className="pointer-events-none absolute start-2.5 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
                    <input
                        type="search"
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        onKeyDown={(e) => { if (e.key === 'Escape') setQ(''); }}
                        placeholder={t('nd.nav.jump')}
                        aria-label={t('nd.nav.jumpLabel')}
                        data-testid="nav-filter"
                        className="h-9 w-full rounded-lg border border-transparent bg-active ps-8 pe-8 text-[13px] text-ink placeholder:text-ink-3 focus:border-[var(--accent)] focus:bg-surface focus:outline-none [&::-webkit-search-cancel-button]:appearance-none"
                    />
                    {q !== '' ? <button type="button" onClick={() => setQ('')} aria-label={t('common.clear')} className="absolute end-1.5 top-1/2 grid size-6 -translate-y-1/2 place-items-center rounded-md text-ink-3 hover:bg-hover"><X className="size-3.5" aria-hidden /></button> : null}
                </div>
            ) : null}

            <nav className="-mx-1 flex flex-1 flex-col gap-0.5 overflow-y-auto overflow-x-hidden px-1" aria-label={t('nav.main')} data-testid="sidebar">
                {searching ? (
                    found.length === 0 ? <p className="px-2.5 py-3 text-[13px] text-ink-3" role="status">{t('nd.nav.none')}</p> : <div className="flex flex-col gap-0.5" role="status" aria-live="polite">{found.map((n) => link(n))}</div>
                ) : groups.map(({ group, items: groupItemsList }, gi) => {
                    const single = groupItemsList.length === 1;   // one entry (Books, Settings...) is a plain link, no group header
                    const gk = single ? null : groupLabelKey(group);
                    const collapsible = gk !== null && !rail;
                    const open = !collapsible || isOpen(group);
                    const waiting = groupItemsList.reduce((sum, n) => sum + (n.badge ?? 0), 0);
                    const GroupIcon = GROUP_ICONS[group] ?? LayoutDashboard;
                    const groupActive = group === currentGroup;
                    return (
                        <div key={group} className={cn('flex flex-col gap-0.5', gi > 0 && 'mt-1.5')} data-nav-group={group}>
                            {gk && !rail ? (
                                <button
                                    type="button"
                                    onClick={() => toggle(group)}
                                    aria-expanded={open}
                                    aria-controls={`nav-group-${group}`}
                                    data-nav-toggle={group}
                                    data-active={groupActive ? 'true' : undefined}
                                    className={cn('flex h-8 w-full items-center gap-2 rounded-lg px-2.5 text-start text-[12px] font-semibold tracking-wide uppercase transition-colors focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-[var(--accent)]', groupActive ? 'bg-hover text-accent' : 'text-ink-3 hover:bg-hover hover:text-ink')}
                                >
                                    <GroupIcon className="size-4 shrink-0" aria-hidden />
                                    <span className="min-w-0 flex-1 truncate">{t(gk)}</span>
                                    {!open && waiting > 0 ? <span className="size-2 shrink-0 rounded-full bg-danger-solid" data-testid={`nav-group-dot-${group}`}><span className="sr-only">{t('nav.transfers.badge', { n: waiting })}</span></span> : null}
                                    <ChevronDown className={cn('size-3.5 shrink-0 transition-transform', !open && '-rotate-90 rtl:rotate-90')} aria-hidden />
                                </button>
                            ) : null}
                            {gk && rail ? <div className="mx-3 my-1 h-px bg-line" role="presentation" /> : null}
                            <div id={`nav-group-${group}`} hidden={!open} className={cn(open ? 'flex flex-col gap-0.5' : 'hidden', collapsible && 'ms-[18px] border-s border-line ps-1.5')}>
                                {groupItemsList.map((n) => link(n))}
                            </div>
                        </div>
                    );
                })}
            </nav>
            {tip && rail ? <span role="presentation" className="pointer-events-none fixed z-[90] -translate-y-1/2 rounded-md bg-[var(--ink)] px-2 py-1 text-[12px] font-medium whitespace-nowrap text-[var(--surface)] shadow-lg rtl:-translate-x-full" style={{ top: tip.top, left: tip.left }}>{tip.label}</span> : null}

            <div className="mt-2 border-t border-line pt-2"><UserMenu rail={rail} /></div>
        </>
    );
}
