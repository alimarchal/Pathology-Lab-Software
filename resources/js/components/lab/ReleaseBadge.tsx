import { Badge } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import type { ReportRow } from '@/lib/lab/types';

export function ReleaseBadge({ r }: { r: Pick<ReportRow, 'held' | 'released_at' | 'released_unpaid' | 'status'> }) {
    const { t } = useI18n();
    if (r.status !== 'final') return <span className="text-ink-3">–</span>;
    if (r.held) return <Badge tone="warning" dot>{t('lab.reports.held')}</Badge>;
    return <Badge tone={r.released_unpaid ? 'warning' : 'success'}>{r.released_unpaid ? t('lab.reports.releasedUnpaid') : t('lab.reports.released')}</Badge>;
}
