import { Link, usePage } from '@inertiajs/react';
import { Menu } from 'lucide-react';
import { cn } from '@/lib/cn';
import { useI18n } from '@/lib/i18n';
import { activeNavItem, navIcon, navLabelKey } from '@/lib/nav';
import type { SharedProps } from '@/types/shared';

/** Daily screens first; the first four this person may open become the phone tab bar. */
const DAILY = ['dashboard', 'new_order', 'orders', 'samples', 'results', 'approvals', 'patients', 'reports', 'billing', 'shifts', 'accounting', 'inventory', 'portal'];

export function BottomTabs({ onMore }: { onMore: () => void }) {
    const { url, props } = usePage<SharedProps>();
    const { t } = useI18n();
    const all = props.nav?.items ?? [];
    const items = DAILY.map((k) => all.find((i) => i.key === k)).filter((i) => i !== undefined).slice(0, 4);
    const current = activeNavItem(props.nav, url);
    const tab = 'relative flex min-w-0 flex-1 flex-col items-center justify-center gap-0.5 pt-1.5 pb-1 text-[10.5px] font-medium';
    return (
        <nav aria-label={t('shell.tabs')} className="glass no-print pb-safe fixed inset-x-0 bottom-0 z-30 border-t border-line" data-testid="bottom-tabs">
            <ul className="mx-auto flex h-14 max-w-lg items-stretch">
                {items.map((item) => {
                    const Icon = navIcon(item.key);
                    const on = current?.key === item.key;
                    const k = navLabelKey(item.key);
                    return (
                        <li key={item.key} className="flex min-w-0 flex-1">
                            <Link href={item.href} aria-current={on ? 'page' : undefined} className={cn(tab, on ? 'text-accent' : 'text-ink-3')}>
                                <span className="relative">
                                    <Icon className="size-6" strokeWidth={on ? 2.2 : 1.8} aria-hidden />
                                    {item.badge ? <span className="absolute -end-1 -top-0.5 size-2.5 rounded-full bg-danger-solid" aria-hidden /> : null}
                                </span>
                                <span className="max-w-full truncate px-1">{k ? t(k) : item.label}</span>
                            </Link>
                        </li>
                    );
                })}
                <li className="flex min-w-0 flex-1">
                    <button type="button" onClick={onMore} className={cn(tab, current && !items.some((i) => i.key === current.key) ? 'text-accent' : 'text-ink-3')} data-testid="tab-more">
                        <Menu className="size-6" strokeWidth={1.8} aria-hidden />
                        <span>{t('shell.more')}</span>
                    </button>
                </li>
            </ul>
        </nav>
    );
}
