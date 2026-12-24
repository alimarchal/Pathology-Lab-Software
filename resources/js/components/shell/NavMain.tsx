import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Link, usePage } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { cn } from '@/lib/cn';
import { useI18n } from '@/lib/i18n';
import { activeNavItem, groupIcon, groupLabelKey, groupNav, navIcon, navLabelKey, type NavGroup } from '@/lib/nav';
import { readJson, writeJson } from '@/lib/storage';
import type { NavItem, SharedProps } from '@/types/shared';

function Badge({ n, dot }: { n: number | undefined; dot?: boolean }) {
    const { t } = useI18n();
    if (!n) return null;
    return (
        <span className={cn('grid place-items-center rounded-full bg-danger-solid leading-none font-semibold text-white tabular-nums', dot ? 'absolute -end-1 -top-1 h-4 min-w-4 px-1 text-[10px]' : 'h-5 min-w-5 px-1.5 text-[11px]')}>
            <span aria-hidden>{n > 99 ? '99+' : n}</span>
            <span className="sr-only">{t('nav.transfers.badge', { n })}</span>
        </span>
    );
}

function useLabel() {
    const { t } = useI18n();
    return {
        item: (i: NavItem) => {
            const k = navLabelKey(i.key);
            return k ? t(k) : i.label;
        },
        group: (g: string) => {
            const k = groupLabelKey(g);
            return k ? t(k) : g;
        },
    };
}

function ItemLink({ item, active, onNavigate }: { item: NavItem; active: boolean; onNavigate?: () => void }) {
    const label = useLabel().item(item);
    const Icon = navIcon(item.key);
    return (
        <Link
            href={item.href}
            onClick={onNavigate}
            aria-current={active ? 'page' : undefined}
            data-nav-key={item.key}
            title={label}
            className={cn(
                'group/item relative flex h-10 items-center gap-2.5 rounded-[10px] px-2.5 text-[14px] font-medium transition lg:h-9 lg:text-[13.5px]',
                active ? 'bg-accent-soft text-accent' : 'text-ink-2 hover:bg-hover hover:text-ink',
            )}
        >
            {active ? <span className="absolute inset-y-2 start-0 w-[3px] rounded-full bg-accent-solid" aria-hidden /> : null}
            <Icon className={cn('size-[18px] shrink-0', active ? 'text-accent' : 'text-ink-3 group-hover/item:text-ink-2')} aria-hidden />
            <span className="min-w-0 flex-1 truncate">{label}</span>
            {item.badge ? <span data-testid={`nav-badge-${item.key}`}><Badge n={item.badge} /></span> : null}
        </Link>
    );
}

/** Grouped menu built ONLY from the server's `nav.items` (already filtered by permission). Open groups are remembered per user. */
export function NavMain({ collapsed, onNavigate }: { collapsed?: boolean; onNavigate?: () => void }) {
    const { url, props } = usePage<SharedProps>();
    const { t } = useI18n();
    const label = useLabel();
    const items = props.nav?.items ?? [];
    const groups = groupNav(items);
    const current = activeNavItem(items, url);
    const currentGroup = current?.group ?? null;
    const key = `lab.nav.groups.${props.auth?.user.id ?? 'anon'}`;
    const [open, setOpen] = useState<Record<string, boolean>>(() => readJson(key, {}));
    const isOpen = (g: string) => open[g] ?? (g === currentGroup || g === 'overview');

    const save = (next: Record<string, boolean>) => {
        writeJson(key, next);
        window.dispatchEvent(new CustomEvent('lab:pref', { detail: { sidebar: next } }));
        return next;
    };

    // landing on a page inside a closed group opens it: the current page is never hidden
    useEffect(() => {
        if (currentGroup !== null && open[currentGroup] === false) setOpen((o) => save({ ...o, [currentGroup]: true }));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [currentGroup]);

    if (collapsed) return <NavRail groups={groups} current={current} />;

    return (
        <nav aria-label={t('nav.main')} className="flex flex-col gap-1">
            {groups.map((g) => {
                const single = groups.length === 1;
                const expanded = single || isOpen(g.key);
                const waiting = g.items.reduce((n, i) => n + (i.badge ?? 0), 0);
                return (
                    <div key={g.key} data-nav-group={g.key}>
                        <button
                            type="button"
                            onClick={() => setOpen((o) => save({ ...o, [g.key]: !isOpen(g.key) }))}
                            aria-expanded={expanded}
                            aria-controls={`nav-group-${g.key}`}
                            disabled={single}
                            data-nav-toggle={g.key}
                            className="flex h-8 w-full items-center gap-1.5 rounded-lg px-2.5 text-start text-[11.5px] font-semibold tracking-wide text-ink-3 uppercase transition enabled:hover:text-ink"
                        >
                            <span className="min-w-0 flex-1 truncate">{label.group(g.key)}</span>
                            {!expanded && waiting > 0 ? <span className="size-2 rounded-full bg-danger-solid" data-testid={`nav-group-dot-${g.key}`}><span className="sr-only">{t('nav.transfers.badge', { n: waiting })}</span></span> : null}
                            {!expanded && waiting === 0 && g.key === currentGroup ? <span className="size-1.5 rounded-full bg-accent-solid" aria-hidden /> : null}
                            {single ? null : <ChevronRight className={cn('size-3.5 shrink-0 transition-transform duration-200', expanded ? 'rotate-90' : 'rtl:rotate-180')} aria-hidden />}
                        </button>
                        <div id={`nav-group-${g.key}`} hidden={!expanded} className="pb-1.5">
                            <ul className="flex flex-col gap-0.5">
                                {g.items.map((i) => <li key={i.key}><ItemLink item={i} active={current?.key === i.key} onNavigate={onNavigate} /></li>)}
                            </ul>
                        </div>
                    </div>
                );
            })}
        </nav>
    );
}

/** Icon sidebar: one button per group with a flyout (fixed position, so the scroll area never clips it). */
function NavRail({ groups, current }: { groups: ReadonlyArray<NavGroup>; current: NavItem | null }) {
    const { t } = useI18n();
    const label = useLabel();
    const [openKey, setOpenKey] = useState<string | null>(null);
    const [pos, setPos] = useState<{ top: number; inset: number } | null>(null);
    const buttons = useRef<Record<string, HTMLButtonElement | null>>({});
    const panel = useRef<HTMLDivElement>(null);

    const close = useCallback((focus: boolean) => setOpenKey((k) => {
        if (k && focus) buttons.current[k]?.focus();
        return null;
    }), []);

    useLayoutEffect(() => {
        const b = openKey ? buttons.current[openKey]?.getBoundingClientRect() : undefined;
        if (!b) return;
        const rtl = document.documentElement.dir === 'rtl';
        const top = Math.max(8, Math.min(b.top - 6, window.innerHeight - (panel.current?.offsetHeight ?? 0) - 8));
        setPos({ top, inset: rtl ? window.innerWidth - b.left + 10 : b.right + 10 });
    }, [openKey]);

    useEffect(() => {
        if (!openKey) return;
        const onDown = (e: PointerEvent) => {
            const el = e.target as Node;
            if (!panel.current?.contains(el) && !buttons.current[openKey]?.contains(el)) close(false);
        };
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') close(true);
        };
        document.addEventListener('pointerdown', onDown);
        document.addEventListener('keydown', onKey);
        panel.current?.querySelector<HTMLElement>('a')?.focus();
        return () => {
            document.removeEventListener('pointerdown', onDown);
            document.removeEventListener('keydown', onKey);
        };
    }, [openKey, close]);

    const group = groups.find((g) => g.key === openKey);

    return (
        <nav aria-label={t('nav.main')}>
            <ul className="flex flex-col items-center gap-1">
                {groups.map((g) => {
                    const Icon = groupIcon(g);
                    const active = current?.group === g.key;
                    return (
                        <li key={g.key}>
                            <button
                                ref={(el) => { buttons.current[g.key] = el; }}
                                type="button"
                                title={label.group(g.key)}
                                aria-expanded={openKey === g.key}
                                data-nav-group={g.key}
                                onClick={() => setOpenKey((k) => (k === g.key ? null : g.key))}
                                className={cn('relative grid size-10 place-items-center rounded-[11px] transition', active ? 'bg-accent-soft text-accent' : 'text-ink-3 hover:bg-hover hover:text-ink', openKey === g.key && !active && 'bg-active text-ink')}
                            >
                                <Icon className="size-[19px]" aria-hidden />
                                <span className="sr-only">{label.group(g.key)}</span>
                                <Badge n={g.items.reduce((n, i) => n + (i.badge ?? 0), 0)} dot />
                            </button>
                        </li>
                    );
                })}
            </ul>
            {group ? createPortal(
                <div ref={panel} role="group" aria-label={label.group(group.key)} className="glass anim-pop fixed z-[60] w-60 rounded-[14px] p-1.5 shadow-[var(--shadow-lg)]" style={{ top: pos?.top ?? -9999, insetInlineStart: pos?.inset ?? 0 }} data-testid="nav-flyout">
                    <p className="px-2.5 pt-1.5 pb-1 text-[11px] font-semibold tracking-wide text-ink-3 uppercase">{label.group(group.key)}</p>
                    <ul className="flex flex-col gap-0.5">
                        {group.items.map((i) => <li key={i.key}><ItemLink item={i} active={current?.key === i.key} onNavigate={() => close(false)} /></li>)}
                    </ul>
                </div>,
                document.body,
            ) : null}
        </nav>
    );
}
