import { Link, usePage } from '@inertiajs/react';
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

/** Sidebar content: built ONLY from the server-shared `nav.items` (already filtered by effective permissions). */
export function SidebarContent({ rail, onNavigate }: { rail: boolean; onNavigate?: () => void }) {
    const { t } = useI18n();
    const { url, props } = usePage<SharedProps>();
    const items = props.nav?.items ?? [];
    const landing = props.nav?.landing.href ?? '/';
    const path = url.split('?')[0] ?? url;

    return (
        <>
            <Link href={landing} onClick={onNavigate} className={cn('flex items-center gap-2.5 px-2 pb-4', rail && 'justify-center')} title={props.app.name}>
                <span className="grid size-8 shrink-0 place-items-center rounded-[9px] bg-accent-solid text-sm font-semibold text-white">P</span>
                <span className={rail ? 'sr-only' : 'truncate text-[15px] font-semibold tracking-tight text-ink'}>{props.app.name}</span>
            </Link>

            <BranchSwitcher rail={rail} />

            <nav className="flex flex-1 flex-col gap-0.5 overflow-auto" aria-label={t('nav.main')} data-testid="sidebar">
                {groupItems(items).map(({ group, items: groupItemsList }, gi) => {
                    const gk = groupLabelKey(group);
                    return (
                        <div key={group} className={cn('flex flex-col gap-0.5', gi > 0 && 'mt-2')} data-nav-group={group}>
                            {gk && !rail ? <p className="px-2.5 pt-1 pb-1 text-[11px] font-semibold tracking-wide text-ink-3 uppercase">{t(gk)}</p> : null}
                            {gk && rail ? <div className="mx-3 mb-1 h-px bg-line" role="presentation" /> : null}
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
                                            'flex h-9 items-center gap-3 rounded-lg px-2.5 text-[14px] font-medium transition',
                                            rail && 'justify-center',
                                            active ? 'bg-accent-soft text-accent' : 'text-ink-2 hover:bg-hover hover:text-ink',
                                        )}
                                    >
                                        <span className="relative shrink-0">
                                            <Icon className="size-[18px]" strokeWidth={active ? 2.2 : 1.9} aria-hidden />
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
                    );
                })}
            </nav>

            <UserMenu rail={rail} />
        </>
    );
}
