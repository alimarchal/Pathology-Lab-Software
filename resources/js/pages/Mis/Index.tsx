import { Link } from '@inertiajs/react';
import { BarChart3, Banknote, Boxes, FlaskConical, ShieldCheck, TrendingUp, type LucideIcon } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Card, EmptyState } from '@/components/ui';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Entry {
    key: string;
    group: string;
    title: string;
    money: boolean;
    summary: boolean;
}

const ICON: Record<string, LucideIcon> = { money: Banknote, sales: TrendingUp, lab: FlaskConical, quality: ShieldCheck, store: Boxes };

export default function MisIndex({ reports, groups }: { reports: Entry[]; groups: string[] }) {
    const { t } = useI18n();
    const title = t('mis.title');

    return (
        <AppLayout title={title} wide>
            <div className="mb-5">
                <h1 className="text-xl font-semibold text-ink">{title}</h1>
                <p className="max-w-3xl text-[14px] text-ink-2">{t('mis.intro')}</p>
            </div>
            {reports.length === 0 ? (
                <Card><EmptyState icon={BarChart3} title={t('mis.none')} description={t('mis.noneHint')} /></Card>
            ) : (
                <div className="flex flex-col gap-7">
                    {groups.map((g) => {
                        const list = reports.filter((r) => r.group === g);
                        if (list.length === 0) return null;
                        const Icon = ICON[g] ?? BarChart3;
                        return (
                            <section key={g} aria-labelledby={`mis-g-${g}`} data-testid={`mis-group-${g}`}>
                                <h2 id={`mis-g-${g}`} className="mb-3 flex items-center gap-2 text-[13px] font-semibold tracking-wide text-ink-3 uppercase">
                                    <Icon className="size-4" aria-hidden />
                                    {t(`mis.group.${g}` as MessageKey)}
                                </h2>
                                <ul className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
                                    {list.map((r) => (
                                        <li key={r.key}>
                                            <Link
                                                href={`/mis/${r.key}`}
                                                data-testid={`mis-open-${r.key}`}
                                                className="focus-ring flex h-full flex-col gap-1.5 rounded-2xl bg-surface p-4 shadow-sm transition hover:shadow-md"
                                            >
                                                <span className="flex items-start justify-between gap-2">
                                                    <span className="text-[15px] font-semibold text-ink">{t(`mis.r.${r.key}.title` as MessageKey)}</span>
                                                    {r.money ? <Badge tone="accent">{t('mis.money')}</Badge> : null}
                                                </span>
                                                <span className="text-[13px] leading-snug text-ink-2">{t(`mis.r.${r.key}.desc` as MessageKey)}</span>
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        );
                    })}
                </div>
            )}
        </AppLayout>
    );
}
