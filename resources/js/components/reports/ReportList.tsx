import { useCallback, useEffect, useState } from 'react';
import { FileText } from 'lucide-react';
import { Button, Card, EmptyState, Skeleton } from '@/components/ui';
import { ReportRowCard } from '@/components/reports/ReportRowCard';
import { api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import type { ReportRow } from '@/lib/lab/types';

/** Every report of one order, one card each (an order can have several separate reports). Loads from the existing reports list; handles loading, empty and error. */
export function ReportList({ orderId, currentId, title, reloadKey, minCount = 0 }: { orderId: string; currentId?: string; title?: string; reloadKey?: number; minCount?: number }) {
    const { t } = useI18n();
    const [rows, setRows] = useState<ReportRow[] | null>(null);
    const [failed, setFailed] = useState(false);

    const load = useCallback(() => {
        setFailed(false);
        api.get<{ data: ReportRow[] }>('/reports/list', { 'filter[order_id]': orderId, per_page: 100 })
            .then((r) => setRows(r.data.filter((x) => x.status !== 'superseded').sort((a, b) => a.report_no.localeCompare(b.report_no, undefined, { numeric: true }))))
            .catch(() => { setRows([]); setFailed(true); });
    }, [orderId]);
    useEffect(load, [load, reloadKey]);

    const count = rows?.length ?? 0;
    if (rows !== null && !failed && count < minCount) return null;
    return (
        <Card className="p-5 sm:p-6" data-testid="report-card">
            <div className="mb-4 flex items-baseline justify-between gap-3">
                <h2 className="text-[17px] leading-6 font-semibold tracking-tight text-ink">{title ?? t('ui.rep.title')}</h2>
                {rows && count > 0 ? <span className="text-[13px] text-ink-3">{count === 1 ? t('ui.rep.count1') : t('ui.rep.count', { n: count })}</span> : null}
            </div>
            {rows === null ? (
                <div className="flex flex-col gap-3" role="status" aria-label={t('ui.rep.loading')}>
                    {[0, 1].map((i) => <Skeleton key={i} className="h-[92px] w-full rounded-xl" />)}
                </div>
            ) : failed ? (
                <div className="flex flex-col items-start gap-3" role="alert"><p className="text-[14px] text-danger">{t('ui.rep.failed')}</p><Button size="sm" onClick={load}>{t('common.retry')}</Button></div>
            ) : count === 0 ? (
                <EmptyState icon={FileText} title={t('ui.rep.empty')} description={t('ui.rep.emptyHint')} />
            ) : (
                <ul className="flex flex-col gap-3">{rows.map((r) => <ReportRowCard key={r.id} report={r} current={r.id === currentId} />)}</ul>
            )}
        </Card>
    );
}
