import { router } from '@inertiajs/react';
import { Tabs } from '@/components/ui';
import { usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';

/** Samples section switch: the tube list and the branch transfers (Transfers is shown only to users who may send or receive). */
export function SamplesTabs({ active }: { active: 'tubes' | 'transfers' }) {
    const { t } = useI18n();
    const { canAny } = usePermission();
    if (!canAny(['samples.transfer', 'samples.receive_transfer'])) return null;
    return (
        <div className="mb-3">
            <Tabs
                items={[{ key: 'tubes', label: t('xfer.tab.tubes') }, { key: 'transfers', label: t('xfer.tab.transfers') }]} value={active}
                onChange={(k) => router.visit(k === 'tubes' ? '/samples' : '/samples/transfers')}
            />
        </div>
    );
}
