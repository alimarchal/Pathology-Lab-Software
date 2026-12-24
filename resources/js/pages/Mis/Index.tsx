import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { BarChart3, ChevronRight, Search, SearchX } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Card, EmptyState } from '@/components/ui';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Entry {
    key: string;
    group: string;
    title: string;
    money: boolean;
    summary: boolean;
}

/** Every business report the user may open, grouped, in one plain list. */
export default function MisIndex({ reports, groups }: { reports: Entry[]; groups: string[] }) {
    const { t } = useI18n();
    const [q, setQ] = useState('');
    const rows = reports.map((r) => ({ key: r.key, group: r.group, title: t(`mis.r.${r.key}.title` as MessageKey), desc: t(`mis.r.${r.key}.desc` as MessageKey) }));
    const needle = q.trim().toLowerCase();
    const found = needle === '' ? rows : rows.filter((r) => `${r.title} ${r.desc}`.toLowerCase().includes(needle));

    return (
        <AppLayout title={t('mis.title')}>
            {reports.length === 0 ? (
                <Card><EmptyState icon={BarChart3} title={t('mis.none')} description={t('mis.noneHint')} /></Card>
            ) : (
                <Card className="overflow-hidden">
                    <div className="border-b border-line px-4 py-4 sm:px-6">
                        <div className="relative sm:max-w-md">
                            <Search className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
                            <input
                                type="search"
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                                placeholder={t('mis.search')}
                                aria-label={t('mis.search')}
                                data-testid="mis-search"
                                className="h-9 w-full rounded-[10px] bg-active ps-9 pe-3 text-sm text-ink placeholder:text-ink-3 focus:shadow-[0_0_0_1px_var(--accent),var(--ring)]"
                            />
                        </div>
                    </div>
                    {found.length === 0 ? <EmptyState icon={SearchX} title={t('mis.noMatch')} /> : null}
                    {groups.map((g) => {
                        const list = found.filter((r) => r.group === g);
                        if (list.length === 0) return null;
                        return (
                            <section key={g} aria-labelledby={`mis-g-${g}`} data-testid={`mis-group-${g}`} className="border-b border-line pb-2 last:border-0">
                                <h2 id={`mis-g-${g}`} className="px-4 pt-4 pb-1 text-xs font-medium tracking-wide text-ink-3 sm:px-6">{t(`mis.group.${g}` as MessageKey)}</h2>
                                <ul>
                                    {list.map((r) => (
                                        <li key={r.key}>
                                            <Link href={`/mis/${r.key}`} data-testid={`mis-open-${r.key}`} className="flex items-center gap-4 px-4 py-2.5 transition hover:bg-hover focus-visible:bg-hover sm:px-6">
                                                <span className="min-w-0 flex-1 md:grid md:grid-cols-[17rem_minmax(0,1fr)] md:items-baseline md:gap-4">
                                                    <span className="block text-[14px] font-medium text-ink">{r.title}</span>
                                                    <span className="block text-[13px] text-ink-3">{r.desc}</span>
                                                </span>
                                                <ChevronRight className="size-4 shrink-0 text-ink-3 rtl:rotate-180" aria-hidden />
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        );
                    })}
                </Card>
            )}
        </AppLayout>
    );
}
