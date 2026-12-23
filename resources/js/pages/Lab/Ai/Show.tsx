import { useState } from 'react';
import { FlaskConical } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { AnalysisCard } from '@/components/ai/AnalysisCard';
import { Card, LinkButton } from '@/components/ui';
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
        <AppLayout
            title={t('ai.show.title')}
            subtitle={<>{a.order_no ? <><span className="ltr-iso">{a.order_no}</span> · </> : null}{formatDate(a.created_at, true)}</>}
            narrow
            crumbs={[{ label: t('nav.i.ai'), href: '/lab/ai/analyses' }, { label: t('ai.show.title') }]}
            actions={<LinkButton href={`/lab/orders/${a.order_id}/results`} icon={<FlaskConical className="size-4" aria-hidden />}>{t('lab.openSheet')}</LinkButton>}
        >
            <Card className="ai-panel ai-glass p-5 sm:p-6">
                <AnalysisCard analysis={a} warning={ai_warning} languages={ai.languages} canReview={can.review} canRequest={false} onChange={setA} />
            </Card>
        </AppLayout>
    );
}
