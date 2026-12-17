import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { AiPanel } from '@/components/ai/AiPanel';
import { useI18n } from '@/lib/i18n';

/** Full-page AI panel for one order (deep link from the analyses list and notifications). */
export default function AiOrder({ order_id }: { order_id: string }) {
    const { t } = useI18n();
    return (
        <AppLayout title={t('ai.panel.title')}>
            <div className="mb-4">
                <Link href={`/lab/orders/${order_id}/results`} className="inline-flex items-center gap-1.5 text-[14px] font-medium text-accent hover:underline">
                    <ArrowLeft className="size-4 rtl:rotate-180" aria-hidden />
                    {t('ai.backToResults')}
                </Link>
            </div>
            <AiPanel orderId={order_id} />
        </AppLayout>
    );
}
