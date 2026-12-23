import { useMemo } from 'react';
import { Contrast, Download, FileText, Printer, Send } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { StatusBadge } from '@/components/lab/badges';
import { ReleaseBadge } from '@/components/lab/ReleaseBadge';
import type { ReportRow } from '@/lib/lab/types';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { formatDate } from '@/lib/format';

const DEFAULTS = { sort: '-generated_at' };

/** Every generated report: open, print, download or send from the row. */
export default function ReportsIndex() {
    const { t } = useI18n();
    const { can } = usePermission();
    const list = useFetchList<ReportRow>('/reports/list', { defaults: DEFAULTS });
    const filters = useMemo<FilterDef[]>(() => [
        { key: 'patient', type: 'text', label: t('lab.f.patient'), placeholder: t('lab.f.patientPh') },
        { key: 'report_no', type: 'text', label: t('lab.reports.no') },
        { key: 'order_no', type: 'text', label: t('lab.f.orderNo') },
        { key: 'status', type: 'select', label: t('lab.f.status'), options: [{ value: '', label: t('lab.f.any') }, { value: 'final', label: t('lab.status.final') }, { value: 'superseded', label: t('lab.status.superseded') }, { value: 'cancelled', label: t('lab.status.cancelled') }] },
        { key: 'released', type: 'select', label: t('lab.reports.release'), options: [{ value: '1', label: t('lab.reports.released') }, { value: '0', label: t('lab.reports.notReleased') }] },
        { key: 'held', type: 'boolean', label: t('lab.reports.held') },
        { key: 'is_partial', type: 'select', label: t('lab.reports.partial'), options: [{ value: '', label: t('lab.f.any') }, { value: '1', label: t('common.yes') }, { value: '0', label: t('lab.reports.no_') }] },
        { key: 'version', type: 'select', label: t('lab.reports.version'), options: [{ value: '', label: t('lab.f.any') }, { value: '1', label: 'v1' }, { value: '2', label: 'v2+' }] },
        { key: 'date', type: 'dateRange', label: t('lab.reports.generated'), fromKey: 'from', toKey: 'to' },
    ], [t]);
    const columns = useMemo<DataListColumn<ReportRow>[]>(() => [
        { key: 'no', header: t('lab.reports.no'), sortKey: 'report_no', required: true, card: 'title', cell: (r) => <span className="ltr-iso whitespace-nowrap font-medium">{r.report_no}</span>, value: (r) => r.report_no },
        { key: 'patient', header: t('lab.f.patient'), card: 'subtitle', cell: (r) => r.patient?.name ?? '', value: (r) => r.patient?.name ?? '', printWidth: 2 },
        { key: 'mrn', header: t('lab.f.mrn'), show: 'lg', cell: (r) => <span className="ltr-iso whitespace-nowrap">{r.patient?.mrn ?? ''}</span>, value: (r) => r.patient?.mrn ?? '' },
        { key: 'order', header: t('lab.f.orderNo'), show: 'lg', cell: (r) => <span className="ltr-iso whitespace-nowrap">{r.order_no}</span>, value: (r) => r.order_no },
        { key: 'version', header: t('lab.reports.version'), sortKey: 'version', show: 'xl', cell: (r) => `v${r.version}${r.is_partial ? ` · ${t('lab.reports.partial')}` : ''}`, value: (r) => `v${r.version}` },
        { key: 'status', header: t('lab.f.status'), sortKey: 'status', cell: (r) => <StatusBadge status={r.status} />, value: (r) => r.status },
        { key: 'release', header: t('lab.reports.release'), card: 'badge', cell: (r) => <ReleaseBadge r={r} />, value: (r) => (r.held ? 'held' : r.released_at ? 'released' : '') },
        { key: 'pages', header: t('lab.reports.pages'), align: 'end', show: 'xl', defaultHidden: true, cell: (r) => r.pages ?? '', value: (r) => r.pages ?? '' },
        { key: 'generated', header: t('lab.reports.generated'), sortKey: 'generated_at', show: 'xl', cell: (r) => <span className="whitespace-nowrap">{formatDate(r.generated_at, true)}</span>, value: (r) => formatDate(r.generated_at, true) },
    ], [t]);
    /** a held report opens only for the person who signs; the server refuses the PDF to everybody else */
    const mayOpenPdf = (r: ReportRow) => can('reports.print') && (!r.held || can('reports.sign'));
    const openPdf = (r: ReportRow, q: string) => window.open(`/reports/${r.id}/pdf?${q}`, '_blank', 'noopener');
    return (
        <AppLayout title={t('nav.i.reports')}>
            <DataList<ReportRow>
                id="reports" title={t('lab.reports.title')} list={list} rows={list.rows} meta={list.meta ? { ...list.meta, from: (list.meta.current_page - 1) * list.meta.per_page + (list.rows.length ? 1 : 0), to: (list.meta.current_page - 1) * list.meta.per_page + list.rows.length } : null} rowKey={(r) => r.id} rowHref={(r) => `/reports/view/${r.id}`} searchKey="patient" searchPlaceholder={t('lab.f.patientPh')} quickKey="released"
                rowActions={(r) => [
                    { key: 'open', label: t('lab.reports.open'), icon: <FileText className="size-4 text-ink-3" aria-hidden />, href: `/reports/view/${r.id}` },
                    { key: 'print', label: t('rp.print'), icon: <Printer className="size-4 text-ink-3" aria-hidden />, onClick: () => openPdf(r, 'for=print'), hidden: !mayOpenPdf(r) },
                    { key: 'mono', label: t('rp.printMono'), icon: <Contrast className="size-4 text-ink-3" aria-hidden />, onClick: () => openPdf(r, 'colour_mode=mono'), hidden: !mayOpenPdf(r) },
                    { key: 'download', label: t('lab.reports.download'), icon: <Download className="size-4 text-ink-3" aria-hidden />, onClick: () => window.location.assign(`/reports/${r.id}/download`), hidden: !mayOpenPdf(r) },
                    { key: 'send', label: t('lab.delivery.send'), icon: <Send className="size-4 text-ink-3" aria-hidden />, href: `/reports/view/${r.id}?send=1`, hidden: !(r.status === 'final' && !r.held && can('reports.deliver')) },
                ]}
                filters={filters} columns={columns} error={list.error?.message} emptyTitle={t('lab.reports.empty')}
            />
        </AppLayout>
    );
}
