import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Group {
    key: string;
    items: Array<{ key: string; href: string }>;
}

/** One calm page that lists every setup area the user may open, in plain language. Small labs mostly need the first two groups. */
export default function Settings({ groups }: { groups: Group[] }) {
    const { t } = useI18n();
    return (
        <AppLayout title={t('nav.i.settings')}>
            <div className="mx-auto flex max-w-[1100px] flex-col gap-8">
                <p className="max-w-2xl text-[14px] text-ink-3">{t('ad.settings.intro')}</p>
                {groups.map((g) => (
                    <section key={g.key} aria-labelledby={`set-g-${g.key}`}>
                        <h2 id={`set-g-${g.key}`} className="mb-3 text-[13px] font-semibold tracking-wide text-ink-3 uppercase">{t(`ad.settings.g.${g.key}` as MessageKey)}</h2>
                        <ul className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                            {g.items.map((i) => (
                                <li key={i.key}>
                                    <Link href={i.href} className="group flex h-full min-h-[84px] items-center justify-between gap-4 rounded-xl border border-line bg-surface px-5 py-4 shadow-[0_1px_2px_rgb(0_0_0/0.04)] transition hover:-translate-y-px hover:border-line-strong hover:shadow-md">
                                        <span className="min-w-0">
                                            <span className="block text-[15px] font-medium text-ink">{t(`ad.settings.i.${i.key}` as MessageKey)}</span>
                                            <span className="mt-0.5 block text-[13px] text-ink-3">{t(`ad.settings.d.${i.key}` as MessageKey)}</span>
                                        </span>
                                        <ChevronRight className="size-4 shrink-0 text-ink-3 transition group-hover:translate-x-0.5 rtl:rotate-180" aria-hidden />
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </section>
                ))}
            </div>
        </AppLayout>
    );
}
