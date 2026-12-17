import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { AnalysisCard } from '@/components/ai/AnalysisCard';
import { Card } from '@/components/ui';
import type { AiAnalysis, AiWarningData, Lang } from '@/lib/ai/types';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';

interface Props {
    analysis: AiAnalysis;
    ai_warning: AiWarningData;
    can: { review: boolean; request: boolean };
    ai: { languages: Lang[] };
}

/** One analysis, full detail (read-only link target from the list; the doctor can still decide here). */
export default function AiShow({ analysis, ai_warning, can, ai }: Props) {
    const { t } = useI18n();
    const [a, setA] = useState<AiAnalysis>(analysis);
    return (
        <AppLayout title={t('ai.show.title')}>
            <div className="mb-4 flex flex-wrap items-center gap-x-6 gap-y-2">
                <Link href="/lab/ai/analyses" className="inline-flex items-center gap-1.5 text-[14px] font-medium text-accent hover:underline">
                    <ArrowLeft className="size-4 rtl:rotate-180" aria-hidden />
                    {t('ai.backToList')}
                </Link>
                <Link href={`/lab/orders/${a.order_id}/results`} className="text-[14px] font-medium text-accent hover:underline">{t('ai.backToResults')}</Link>
                <span className="text-[13px] text-ink-3">{formatDate(a.created_at, true)}</span>
            </div>
            <Card className="ai-panel ai-glass p-5 sm:p-6">
                <AnalysisCard analysis={a} warning={ai_warning} languages={ai.languages} canReview={can.review} canRequest={false} onChange={setA} />
            </Card>
        </AppLayout>
    );
}
