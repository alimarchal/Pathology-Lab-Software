import { useMemo } from 'react';
import AppLayout from '@/layouts/AppLayout';
import { MasterList } from '@/components/admin/MasterList';
import { SubNav } from '@/components/admin/kit';
import { MASTER_LABEL, masterSpec } from '@/lib/admin/masters';
import { useI18n } from '@/lib/i18n';

export default function MastersIndex({ masters, initial }: { masters: string[]; initial: string | null }) {
    const { t } = useI18n();
    const spec = useMemo(() => (initial ? masterSpec(initial, t) : null), [initial, t]);
    return (
        <AppLayout title={t('ad.settings.i.masters')} wide>
            <SubNav label={t('ad.masters.title')} items={masters.map((m) => ({ href: `/masters/${m}`, label: t(MASTER_LABEL[m] ?? 'ad.masters.title') }))} />
            {spec ? <MasterList key={spec.slug} spec={spec} /> : <p className="text-ink-3">{t('ad.masters.none')}</p>}
        </AppLayout>
    );
}
