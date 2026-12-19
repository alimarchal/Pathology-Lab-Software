import { useCallback, useEffect, useState } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import { BranchSwitcher } from '@/components/shell/BranchSwitcher';
import { UserMenu } from '@/components/shell/UserMenu';
import { GROUP_ORDER, groupLabelKey, isNavActive, navIcon, navLabelKey } from '@/lib/nav';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';
import type { NavItem, SharedProps } from '@/types/shared';

function groupItems(items: ReadonlyArray<NavItem>): Array<{ group: string; items: NavItem[] }> {
    const map = new Map<string, NavItem[]>();
    for (const it of items) map.set(it.group, [...(map.get(it.group) ?? []), it]);
    const known = GROUP_ORDER.filter((g) => map.has(g));
    const extra = [...map.keys()].filter((g) => !GROUP_ORDER.includes(g));
    return [...known, ...extra].map((group) => ({ group, items: map.get(group) ?? [] }));
}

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

    useEffect(() => {
        if (currentGroup === null) return;
        setManual((m) => {
            if (m[currentGroup] !== false) return m;
            const { [currentGroup]: _dropped, ...rest } = m;
            try { window.localStorage.setItem(key, JSON.stringify(rest)); } catch { /* storage unavailable: the choice just is not remembered */ }
            return rest;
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

/** Sidebar content: built ONLY from the server-shared `nav.items` (already filtered by effective permissions). */
export function SidebarContent({ rail, onNavigate }: { rail: boolean; onNavigate?: () => void }) {
    const { t } = useI18n();
    const { url, props } = usePage<SharedProps>();
    const items = props.nav?.items ?? [];
    const landing = props.nav?.landing.href ?? '/';
    const path = url.split('?')[0] ?? url;
    const groups = groupItems(items);
    const currentGroup = groups.find((g) => g.items.some((n) => isNavActive(n, items, path)))?.group ?? null;
    const { isOpen, toggle } = useGroupState(props.auth?.user.id, currentGroup);

    return (
        <>
            <Link href={landing} onClick={onNavigate} className={cn('flex h-10 items-center gap-2.5 rounded-lg px-1.5 pb-0 mb-3 hover:bg-hover', rail && 'justify-center')} title={props.app.name}>
                <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-accent-solid text-sm font-semibold text-white">P</span>
                <span className={rail ? 'sr-only' : 'truncate text-[15px] font-semibold tracking-tight text-ink'}>{props.app.name}</span>
            </Link>

            <BranchSwitcher rail={rail} />

            <nav className="-mx-1 flex flex-1 flex-col gap-0.5 overflow-auto px-1" aria-label={t('nav.main')} data-testid="sidebar">
                {groups.map(({ group, items: groupItemsList }, gi) => {
                    const single = groupItemsList.length === 1;   // one entry (Books, Settings...) is a plain link, no group header
                    const gk = single ? null : groupLabelKey(group);
                    const collapsible = gk !== null && !rail;
                    const open = !collapsible || isOpen(group);
                    const waiting = groupItemsList.reduce((sum, n) => sum + (n.badge ?? 0), 0);
                    return (
                        <div key={group} className={cn('flex flex-col gap-0.5', gi > 0 && 'mt-2')} data-nav-group={group}>
                            {gk && !rail ? (
                                <button
                                    type="button"
                                    onClick={() => toggle(group)}
                                    aria-expanded={open}
                                    aria-controls={`nav-group-${group}`}
                                    data-nav-toggle={group}
                                    className="flex h-7 w-full items-center gap-1 rounded-md px-2.5 text-start text-[11px] font-semibold tracking-wide text-ink-3 uppercase transition hover:text-ink"
                                >
                                    <span className="min-w-0 flex-1 truncate">{t(gk)}</span>
                                    {!open && waiting > 0 ? <span className="size-2 shrink-0 rounded-full bg-danger-solid" data-testid={`nav-group-dot-${group}`}><span className="sr-only">{t('nav.transfers.badge', { n: waiting })}</span></span> : null}
                                    <ChevronDown className={cn('size-3.5 shrink-0 transition-transform', !open && '-rotate-90 rtl:rotate-90')} aria-hidden />
                                </button>
                            ) : null}
                            {gk && rail ? <div className="mx-3 mb-1 h-px bg-line" role="presentation" /> : null}
                            <div id={`nav-group-${group}`} hidden={!open} className={open ? 'flex flex-col gap-0.5' : 'hidden'}>
                            {groupItemsList.map((n) => {
                                const Icon = navIcon(n.key);
                                const lk = navLabelKey(n.key);
                                const label = lk ? t(lk) : n.label;
                                const active = isNavActive(n, items, path);
                                const badge = n.badge ?? 0;
                                return (
                                    <Link
                                        key={n.key}
                                        href={n.href}
                                        data-nav-key={n.key}
                                        onClick={onNavigate}
                                        title={label}
                                        aria-label={rail ? (badge > 0 ? `${label}, ${t('nav.transfers.badge', { n: badge })}` : label) : undefined}
                                        aria-current={active ? 'page' : undefined}
                                        className={cn(
                                            'flex h-9 items-center gap-3 rounded-lg px-2.5 text-[14px] font-medium transition-colors',
                                            rail && 'justify-center',
                                            active ? 'bg-active text-ink' : 'text-ink-2 hover:bg-hover hover:text-ink',
                                        )}
                                    >
                                        <span className="relative shrink-0">
                                            <Icon className={cn('size-[18px]', active && 'text-accent')} strokeWidth={active ? 2.1 : 1.8} aria-hidden />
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
                            })}
                            </div>
                        </div>
                    );
                })}
            </nav>

            <div className="mt-2 border-t border-line pt-2"><UserMenu rail={rail} /></div>
        </>
    );
}
