import AppLayout from '@/layouts/AppLayout';
import { Badge, Card } from '@/components/ui';
import { TwoFactorPanel } from '@/components/account/TwoFactorPanel';
import { useI18n } from '@/lib/i18n';

export default function TwoFactor({ enabled, pending }: { enabled: boolean; pending: boolean }) {
    const { t } = useI18n();
    return (
        <AppLayout title={t('ad.settings.i.two_factor')} subtitle={<Badge dot tone={enabled ? 'success' : 'neutral'}>{enabled ? t('ad.on') : t('ad.off')}</Badge>} narrow>
            <Card className="p-5"><TwoFactorPanel enabled={enabled} pending={pending} /></Card>
        </AppLayout>
    );
}
