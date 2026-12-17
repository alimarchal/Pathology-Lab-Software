import { Settings as Cog, BarChart3 } from 'lucide-react';
import { Link } from '@inertiajs/react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Badge } from '@/components/ui';
import { ConfidenceBadge, UrgencyBadge } from '@/components/ai/parts';
import type { AiAnalysis, AiWarningData } from '@/lib/ai/types';
import { Can } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import type { Paginated } from '@/types/shared';

const ONLY = ['analyses', 'filters'];
const DEFAULTS = { sort: '-created_at' };

/** Analyses list (decision support log). Filters are hidden by default (addendum 16); rows open the full analysis. */
export default function AiIndex({ analyses }: { analyses: Paginated<AiAnalysis>; ai_warning: AiWarningData }) {
    const { t } = useI18n();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const filters: FilterDef[] = [
        { key: 'created', type: 'dateRange', label: t('ai.f.date'), fromKey: 'from', toKey: 'to' },
        { key: 'status', type: 'select', label: t('ai.f.status'), options: (['queued', 'running', 'done', 'failed'] as const).map((s) => ({ value: s, label: t(`ai.status.${s}` as 'ai.status.done') })) },
        { key: 'review_decision', type: 'select', label: t('ai.f.decision'), options: (['accepted', 'edited', 'rejected'] as const).map((s) => ({ value: s, label: t(`ai.decision.${s}` as 'ai.decision.accepted') })) },
        { key: 'confidence_label', type: 'select', label: t('ai.f.confidence'), options: (['high', 'medium', 'low'] as const).map((s) => ({ value: s, label: t(`ai.conf.${s}` as 'ai.conf.high') })) },
        { key: 'source', type: 'select', label: t('ai.f.source'), options: [{ value: 'manual', label: t('ai.det.manual') }, { value: 'auto', label: t('ai.det.auto') }] },
        { key: 'pending_review', type: 'boolean', label: t('ai.f.pending') },
        { key: 'models_disagree', type: 'boolean', label: t('ai.f.disagree') },
    ];
    const columns: DataListColumn<AiAnalysis>[] = [
        { key: 'created', header: t('ai.f.date'), sortKey: 'created_at', required: true, card: 'subtitle', cell: (a) => <span className="whitespace-nowrap">{formatDate(a.created_at, true)}</span>, value: (a) => formatDate(a.created_at, true) },
        { key: 'order', header: t('ai.f.order'), required: true, card: 'title', cell: (a) => <span className="ltr-iso font-medium tabular-nums">{a.order_no ?? ''}</span>, value: (a) => a.order_no ?? '' },
        { key: 'status', header: t('ai.f.status'), card: 'badge', cell: (a) => <StatusCell a={a} />, value: (a) => (a.review_decision ? t(`ai.decision.${a.review_decision}` as 'ai.decision.accepted') : t(`ai.status.${a.status}` as 'ai.status.done')) },
        { key: 'confidence', header: t('ai.confidence'), sortKey: 'confidence_score', cell: (a) => (a.confidence ? <ConfidenceBadge label={a.confidence.label} percent={a.confidence.percent} /> : <span className="text-ink-3">-</span>), value: (a) => (a.confidence ? `${a.confidence.label} ${a.confidence.percent}%` : '') },
        { key: 'urgency', header: t('ai.urgency.title'), sortKey: 'urgency', show: 'lg', cell: (a) => <UrgencyBadge urgency={a.urgency} />, value: (a) => t(`ai.urgency.${a.urgency}` as 'ai.urgency.routine') },
        { key: 'disagree', header: t('ai.f.disagree'), show: 'xl', cell: (a) => (a.confidence?.models_disagree ? <Badge tone="warning">{t('ai.modelsDisagree')}</Badge> : <span className="text-ink-3">-</span>), value: (a) => (a.confidence?.models_disagree ? t('common.yes') : '') },
        { key: 'source', header: t('ai.f.source'), show: 'xl', defaultHidden: true, cell: (a) => (a.source === 'auto' ? t('ai.det.auto') : t('ai.det.manual')), value: (a) => a.source },
        { key: 'print', header: t('ai.printOnReport'), show: 'xl', defaultHidden: true, cell: (a) => (a.printed_on_report ? t('common.yes') : ''), value: (a) => (a.printed_on_report ? t('common.yes') : '') },
    ];
    return (
        <AppLayout
            title={t('ai.index.title')}
            wide
            actions={
                <div className="flex items-center gap-2">
                    <Can perm="ai.configure">
                        <Link href="/lab/ai/usage" className="inline-flex h-9 items-center gap-2 rounded-[10px] bg-surface px-3.5 text-sm font-medium text-ink shadow-sm hover:bg-hover"><BarChart3 className="size-4" aria-hidden /><span className="max-sm:sr-only">{t('ai.usage.title')}</span></Link>
                        <Link href="/lab/ai/settings" className="inline-flex h-9 items-center gap-2 rounded-[10px] bg-surface px-3.5 text-sm font-medium text-ink shadow-sm hover:bg-hover"><Cog className="size-4" aria-hidden /><span className="max-sm:sr-only">{t('ai.settings.title')}</span></Link>
                    </Can>
                </div>
            }
        >
            <DataList<AiAnalysis>
                id="ai-analyses"
                title={t('ai.index.title')}
                list={list}
                rows={analyses.data}
                meta={analyses}
                rowKey={(a) => a.id}
                rowHref={(a) => `/lab/ai/analyses/${a.id}`}
                filters={filters}
                columns={columns}
                emptyTitle={t('ai.index.empty')}
                emptyDescription={t('ai.index.emptyDesc')}
            />
        </AppLayout>
    );
}

function StatusCell({ a }: { a: AiAnalysis }) {
    const { t } = useI18n();
    if (a.status !== 'done') return <Badge tone={a.status === 'failed' ? 'danger' : 'neutral'}>{t(`ai.status.${a.status}` as 'ai.status.done')}</Badge>;
    if (a.review_decision === null) return <Badge tone="accent" dot>{t('ai.pendingShort')}</Badge>;
    return <Badge tone={a.review_decision === 'rejected' ? 'danger' : 'success'}>{t(`ai.decision.${a.review_decision}` as 'ai.decision.accepted')}</Badge>;
}
