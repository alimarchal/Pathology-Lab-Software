import { Link, usePage } from '@inertiajs/react';
import { BranchSwitcher } from '@/components/shell/BranchSwitcher';
import { UserMenu } from '@/components/shell/UserMenu';
import { GROUP_ORDER, groupLabelKey, navIcon, navLabelKey } from '@/lib/nav';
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

            <nav className="flex flex-1 flex-col gap-0.5 overflow-auto" aria-label={t('nav.main')}>
                {groupItems(items).map(({ group, items: groupItemsList }, gi) => {
                    const gk = groupLabelKey(group);
                    return (
                        <div key={group} className={cn('flex flex-col gap-0.5', gi > 0 && 'mt-2')}>
                            {gk && !rail ? <p className="px-2.5 pt-1 pb-1 text-[11px] font-semibold tracking-wide text-ink-3 uppercase">{t(gk)}</p> : null}
                            {gk && rail ? <div className="mx-3 mb-1 h-px bg-line" role="presentation" /> : null}
                            {groupItemsList.map((n) => {
                                const Icon = navIcon(n.key);
                                const lk = navLabelKey(n.key);
                                const label = lk ? t(lk) : n.label;
                                const active = (path === n.href || path.startsWith(`${n.href}/`)) && !items.some((o) => o.href.length > n.href.length && (path === o.href || path.startsWith(`${o.href}/`)));
                                return (
                                    <Link
                                        key={n.key}
                                        href={n.href}
                                        onClick={onNavigate}
                                        title={label}
                                        aria-label={rail ? label : undefined}
                                        aria-current={active ? 'page' : undefined}
                                        className={cn(
                                            'flex h-9 items-center gap-3 rounded-lg px-2.5 text-[14px] font-medium transition',
                                            rail && 'justify-center',
                                            active ? 'bg-accent-soft text-accent' : 'text-ink-2 hover:bg-hover hover:text-ink',
                                        )}
                                    >
                                        <Icon className="size-[18px] shrink-0" strokeWidth={active ? 2.2 : 1.9} aria-hidden />
                                        {rail ? null : <span className="truncate">{label}</span>}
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
