import { useMemo } from 'react';
import { Link, router } from '@inertiajs/react';
import AppLayout from '@/layouts/AppLayout';
import { MasterList } from '@/components/admin/MasterList';
import { controlClass, SelectBox } from '@/components/ui';
import { MASTER_LABEL, masterSpec } from '@/lib/admin/masters';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

/** The lab's own lists (referrers, units, sample types ...): choose a list at the start, edit it beside. */
export default function MastersIndex({ masters, initial }: { masters: string[]; initial: string | null }) {
    const { t } = useI18n();
    const spec = useMemo(() => (initial ? masterSpec(initial, t) : null), [initial, t]);
    const label = (m: string) => t(MASTER_LABEL[m] ?? 'ad.masters.title');
    if (!spec) return <AppLayout title={t('ad.settings.i.masters')}><p className="text-ink-3">{t('ad.masters.none')}</p></AppLayout>;
    const listed = masters.includes(spec.slug);
    return (
        <MasterList
            key={spec.slug}
            spec={spec}
            page={({ action, list }) => (
                <AppLayout title={listed ? t('ad.settings.i.masters') : spec.title} subtitle={listed ? spec.title : undefined} actions={action}>
                    <div className={cn('grid grid-cols-1 gap-4', listed && 'xl:grid-cols-[12.5rem_minmax(0,1fr)]')}>
                        {listed ? (
                            <>
                                <SelectBox className={cn(controlClass, 'no-print sm:max-w-xs xl:hidden')} aria-label={t('ad.masters.title')} value={spec.slug} onChange={(e) => router.visit(`/masters/${e.target.value}`)}>
                                    {masters.map((m) => <option key={m} value={m}>{label(m)}</option>)}
                                </SelectBox>
                                <nav aria-label={t('ad.masters.title')} className="no-print hidden flex-col gap-0.5 xl:flex">
                                    {masters.map((m) => (
                                        <Link key={m} href={`/masters/${m}`} aria-current={m === spec.slug ? 'page' : undefined} className={cn('rounded-[10px] px-3 py-2 text-[13.5px] font-medium transition', m === spec.slug ? 'bg-accent-soft text-accent' : 'text-ink-2 hover:bg-hover hover:text-ink')}>
                                            {label(m)}
                                        </Link>
                                    ))}
                                </nav>
                            </>
                        ) : null}
                        <div className="min-w-0">{list}</div>
                    </div>
                </AppLayout>
            )}
        />
    );
}
