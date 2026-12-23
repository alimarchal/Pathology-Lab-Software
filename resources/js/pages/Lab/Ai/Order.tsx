import { FlaskConical } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { AiPanel } from '@/components/ai/AiPanel';
import { LinkButton } from '@/components/ui';
import { useI18n } from '@/lib/i18n';

/** Full-page AI panel for one order (deep link from the analyses list and notifications). */
export default function AiOrder({ order_id }: { order_id: string }) {
    const { t } = useI18n();
    return (
        <AppLayout
            title={t('ai.panel.title')}
            narrow
            actions={<LinkButton href={`/lab/orders/${order_id}/results`} icon={<FlaskConical className="size-4" aria-hidden />}>{t('lab.openSheet')}</LinkButton>}
        >
            <AiPanel orderId={order_id} />
        </AppLayout>
    );
}
