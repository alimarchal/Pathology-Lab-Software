import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Card } from '@/components/ui';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Group {
    key: string;
    items: Array<{ key: string; href: string }>;
}

/** One calm page that lists every setup area the user may open, in plain language. Small labs mostly need the first two groups. */
export default function Settings({ groups }: { groups: Group[] }) {
    const { t } = useI18n();
    return (
        <AppLayout title={t('ad.settings.title')}>
            <p className="mb-6 max-w-2xl text-[15px] text-ink-2">{t('ad.settings.intro')}</p>
            <div className="grid grid-cols-1 gap-5 lg:grid-cols-2">
                {groups.map((g) => (
                    <Card key={g.key} className="p-2">
                        <h2 className="px-4 pt-3 pb-1 text-[13px] font-semibold tracking-wide text-ink-3 uppercase">{t(`ad.settings.g.${g.key}` as MessageKey)}</h2>
                        <ul>
                            {g.items.map((i) => (
                                <li key={i.key}>
                                    <Link href={i.href} className="group flex min-h-14 items-center justify-between gap-4 rounded-xl px-4 py-2 transition hover:bg-hover">
                                        <span className="min-w-0">
                                            <span className="block text-[15px] font-medium text-ink">{t(`ad.settings.i.${i.key}` as MessageKey)}</span>
                                            <span className="block text-[13px] text-ink-3">{t(`ad.settings.d.${i.key}` as MessageKey)}</span>
                                        </span>
                                        <ChevronRight className="size-4 shrink-0 text-ink-3 rtl:rotate-180" aria-hidden />
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </Card>
                ))}
            </div>
        </AppLayout>
    );
}
