import { useMemo } from 'react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { StatusBadge } from '@/components/lab/badges';
import { ReleaseBadge } from '@/components/lab/ReleaseBadge';
import type { ReportRow } from '@/lib/lab/types';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';

const DEFAULTS = { sort: '-generated_at' };

export default function ReportsIndex() {
    const { t } = useI18n();
    const list = useFetchList<ReportRow>('/reports/list', { defaults: DEFAULTS });
    const filters = useMemo<FilterDef[]>(() => [
        { key: 'patient', type: 'text', label: t('lab.f.patient'), placeholder: t('lab.f.patientPh') },
        { key: 'report_no', type: 'text', label: t('lab.reports.no') },
        { key: 'order_no', type: 'text', label: t('lab.f.orderNo') },
        { key: 'status', type: 'select', label: t('lab.f.status'), options: [{ value: '', label: t('lab.f.any') }, { value: 'final', label: t('lab.status.final') }, { value: 'superseded', label: t('lab.status.superseded') }, { value: 'cancelled', label: t('lab.status.cancelled') }] },
        { key: 'released', type: 'select', label: t('lab.reports.release'), options: [{ value: '', label: t('lab.f.any') }, { value: '1', label: t('lab.reports.released') }, { value: '0', label: t('lab.reports.notReleased') }] },
        { key: 'held', type: 'boolean', label: t('lab.reports.held') },
        { key: 'is_partial', type: 'select', label: t('lab.reports.partial'), options: [{ value: '', label: t('lab.f.any') }, { value: '1', label: t('common.yes') }, { value: '0', label: t('lab.reports.no_') }] },
        { key: 'version', type: 'select', label: t('lab.reports.version'), options: [{ value: '', label: t('lab.f.any') }, { value: '1', label: 'v1' }, { value: '2', label: 'v2+' }] },
        { key: 'date', type: 'dateRange', label: t('lab.reports.generated'), fromKey: 'from', toKey: 'to' },
    ], [t]);
    const columns = useMemo<DataListColumn<ReportRow>[]>(() => [
        { key: 'no', header: t('lab.reports.no'), sortKey: 'report_no', required: true, card: 'title', cell: (r) => <span className="ltr-iso font-medium">{r.report_no}</span>, value: (r) => r.report_no },
        { key: 'patient', header: t('lab.f.patient'), card: 'subtitle', cell: (r) => r.patient?.name ?? '', value: (r) => r.patient?.name ?? '', printWidth: 2 },
        { key: 'mrn', header: t('lab.f.mrn'), show: 'lg', cell: (r) => <span className="ltr-iso">{r.patient?.mrn ?? ''}</span>, value: (r) => r.patient?.mrn ?? '' },
        { key: 'version', header: t('lab.reports.version'), sortKey: 'version', show: 'lg', cell: (r) => `v${r.version}${r.is_partial ? ` · ${t('lab.reports.partial')}` : ''}`, value: (r) => `v${r.version}` },
        { key: 'status', header: t('lab.f.status'), sortKey: 'status', cell: (r) => <StatusBadge status={r.status} />, value: (r) => r.status },
        { key: 'release', header: t('lab.reports.release'), card: 'badge', cell: (r) => <ReleaseBadge r={r} />, value: (r) => (r.held ? 'held' : r.released_at ? 'released' : '') },
        { key: 'pages', header: t('lab.reports.pages'), align: 'end', show: 'xl', cell: (r) => r.pages ?? '', value: (r) => r.pages ?? '' },
        { key: 'generated', header: t('lab.reports.generated'), sortKey: 'generated_at', show: 'xl', cell: (r) => formatDate(r.generated_at, true), value: (r) => formatDate(r.generated_at, true) },
    ], [t]);
    return (
        <AppLayout title={t('lab.reports.title')} wide>
            <DataList<ReportRow> id="reports" title={t('lab.reports.title')} list={list} rows={list.rows} meta={list.meta} rowKey={(r) => r.id} rowHref={(r) => `/reports/view/${r.id}`} searchKey="patient" filters={filters} columns={columns} error={list.error?.message} emptyTitle={t('lab.reports.empty')} />
        </AppLayout>
    );
}
