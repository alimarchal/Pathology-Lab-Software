import { ShieldCheck, ShieldOff } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge } from '@/components/ui';
import { Section } from '@/components/admin/kit';
import { TwoFactorPanel } from '@/components/account/TwoFactorPanel';
import { useI18n } from '@/lib/i18n';

interface Props { enabled: boolean; pending: boolean }

export default function TwoFactor({ enabled, pending }: Props) {
    const { t } = useI18n();
    return (
        <AppLayout title={t('ad.settings.i.two_factor')}>
            <div className="mx-auto flex max-w-2xl flex-col gap-5">
                <Section title={t('ad.settings.i.two_factor')} hint={t('ad.tf.hint')} action={<Badge tone={enabled ? 'success' : 'neutral'}>{enabled ? <ShieldCheck className="me-1 size-3.5" aria-hidden /> : <ShieldOff className="me-1 size-3.5" aria-hidden />}{enabled ? t('ad.on') : t('ad.off')}</Badge>}>
                    <TwoFactorPanel enabled={enabled} pending={pending} />
                </Section>
            </div>
        </AppLayout>
    );
}
