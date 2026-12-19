import type { ReactNode } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { cn } from '@/lib/cn';
import { useI18n, type MessageKey } from '@/lib/i18n';
import type { SharedProps } from '@/types/shared';

/** Two-column settings frame: sub-nav on the left (one list per hub group, only what this person may open), the page on the right. Below lg the sub-nav becomes a scrolling pill row. */
export function SettingsShell({ title, description, actions, children, narrow }: { title: string; description?: string; actions?: ReactNode; children: ReactNode; narrow?: boolean }) {
    const { t } = useI18n();
    const { props, url } = usePage<SharedProps>();
    const path = url.split('?')[0] ?? url;
    const hub = props.nav?.hub ?? [];
    const flat = hub.flatMap((g) => g.items);
    // the longest matching href wins so /settings/integrations/sms lights SMS, not Integrations
    const current = flat.filter((i) => path === i.href || path.startsWith(`${i.href}/`)).sort((a, b) => b.href.length - a.href.length)[0]?.key;

    return (
        <div className="mx-auto grid max-w-[1200px] grid-cols-[minmax(0,1fr)] gap-6 lg:grid-cols-[220px_minmax(0,1fr)] lg:gap-10" data-testid="settings-shell">
            {hub.length > 0 ? (
                <nav aria-label={t('ui.set.nav')} className="no-print min-w-0 lg:sticky lg:top-20 lg:self-start" data-testid="settings-nav">
                    <ul className="-mx-4 flex gap-1 overflow-x-auto px-4 pb-1 lg:mx-0 lg:flex-col lg:gap-5 lg:overflow-visible lg:px-0 lg:pb-0">
                        {hub.map((g) => (
                            <li key={g.key} className="shrink-0 lg:shrink">
                                <p className="mb-1 hidden px-2.5 text-[11px] font-semibold tracking-wide text-ink-3 uppercase lg:block">{t(`ad.settings.g.${g.key}` as MessageKey)}</p>
                                <ul className="flex gap-1 lg:flex-col lg:gap-0.5">
                                    {g.items.map((i) => (
                                        <li key={i.key} className="shrink-0">
                                            <Link href={i.href} aria-current={i.key === current ? 'page' : undefined} className={cn('flex h-9 items-center rounded-lg px-2.5 text-[14px] font-medium whitespace-nowrap transition-colors', i.key === current ? 'bg-active text-ink' : 'text-ink-2 hover:bg-hover hover:text-ink')}>
                                                {t(`ad.settings.i.${i.key}` as MessageKey)}
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            </li>
                        ))}
                    </ul>
                </nav>
            ) : null}
            <div className={cn('min-w-0', narrow && 'max-w-3xl')}>
                <header className="mb-6 flex flex-wrap items-start justify-between gap-4">
                    <div className="min-w-0">
                        <h2 className="text-[22px] leading-8 font-semibold tracking-tight text-ink">{title}</h2>
                        {description ? <p className="mt-1 max-w-2xl text-[14px] text-ink-3">{description}</p> : null}
                    </div>
                    {actions}
                </header>
                <div className="flex flex-col gap-6">{children}</div>
            </div>
        </div>
    );
}
