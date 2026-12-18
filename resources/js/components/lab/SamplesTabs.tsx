import { SubNav } from '@/components/admin/kit';
import { usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';

/** Samples section switch (real links, so each tab has its own address): tubes, the collection desk and branch transfers, each only for who may use it. */
export function SamplesTabs({ active: _active }: { active?: 'tubes' | 'collect' | 'transfers' }) {
    const { t } = useI18n();
    const { can, canAny } = usePermission();
    const shown = [can('samples.view'), can('samples.collect'), canAny(['samples.transfer', 'samples.receive_transfer'])].filter(Boolean).length;
    if (shown < 2) return null;
    return (
        <SubNav
            label={t('nav.i.samples')}
            items={[
                { href: '/samples', label: t('xfer.tab.tubes'), perm: 'samples.view' },
                { href: '/samples/collect', label: t('lab.collect.title'), perm: 'samples.collect' },
                { href: '/samples/transfers', label: t('xfer.tab.transfers'), perm: 'samples.transfer|samples.receive_transfer' },
            ]}
        />
    );
}
