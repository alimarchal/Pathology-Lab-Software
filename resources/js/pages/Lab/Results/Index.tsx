import { useMemo } from 'react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Badge } from '@/components/ui';
import { FlagWord, StatusBadge } from '@/components/lab/badges';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import type { Paginated } from '@/types/shared';
import type { Flag } from '@/lib/lab/types';

interface Row {
    id: string;
    order_id: string;
    order_no: string;
    parameter: string;
    value_text: string | null;
    unit_snapshot: string | null;
    flag: Flag;
    status: string;
    source: string | null;
    is_critical: boolean;
    delta_flag: boolean;
    auto_verified: boolean;
    entered_at: string | null;
    approved_at: string | null;
}

const FLAGS = [['normal', 'lab.flag.normal'], ['low', 'lab.flag.low'], ['high', 'lab.flag.high'], ['critical_low', 'lab.flag.criticalLow'], ['critical_high', 'lab.flag.criticalHigh'], ['abnormal', 'lab.flag.abnormal']] as const;
const ONLY = ['results'];
const DEFAULTS = { sort: '-entered_at' };

/** Result history and the critical-value log (filter "Critical call pending" is the notification deep link). */
export default function ResultsIndex({ results }: { results: Paginated<Row> }) {
    const { t } = useI18n();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const filters = useMemo<FilterDef[]>(() => [
        { key: 'order_no', type: 'text', label: t('lab.f.orderNo') },
        { key: 'status', type: 'select', label: t('lab.f.status'), options: ['draft', 'entered', 'verified', 'approved', 'amended'].map((s) => ({ value: s, label: t(`lab.status.${s}` as 'lab.status.draft') })) },
        { key: 'flag', type: 'select', label: t('lab.col.flag'), options: [{ value: '', label: t('lab.f.any') }, ...FLAGS.map(([value, key]) => ({ value, label: t(key) }))] },
        { key: 'source', type: 'select', label: t('lab.f.source'), options: [{ value: '', label: t('lab.f.any') }, { value: 'manual', label: t('lab.source.manual') }, { value: 'analyzer', label: t('lab.source.analyzer') }, { value: 'imported', label: t('lab.source.imported') }] },
        { key: 'is_critical', type: 'boolean', label: t('lab.f.criticalOnly') },
        { key: 'pending_critical_call', type: 'boolean', label: t('lab.f.callPending') },
        { key: 'delta_flag', type: 'boolean', label: t('lab.f.deltaFail') },
        { key: 'date', type: 'dateRange', label: t('lab.f.entered'), fromKey: 'from', toKey: 'to' },
    ], [t]);
    const columns = useMemo<DataListColumn<Row>[]>(() => [
        { key: 'order', header: t('lab.f.orderNo'), required: true, card: 'title', cell: (r) => <span className="ltr-iso whitespace-nowrap">{r.order_no}</span>, value: (r) => r.order_no },
        { key: 'parameter', header: t('lab.col.parameter'), card: 'subtitle', cell: (r) => r.parameter, value: (r) => r.parameter, printWidth: 2 },
        { key: 'value', header: t('lab.col.result'), cell: (r) => <b className="tabular-nums">{r.value_text} {r.unit_snapshot ?? ''}</b>, value: (r) => `${r.value_text ?? ''} ${r.unit_snapshot ?? ''}` },
        { key: 'flag', header: t('lab.col.flag'), sortKey: 'flag', cell: (r) => <><FlagWord flag={r.flag} />{r.is_critical && !r.flag?.startsWith('critical') ? <Badge tone="danger" dot>{t('lab.flag.critical')}</Badge> : null}</>, value: (r) => r.flag ?? '' },
        { key: 'status', header: t('lab.f.status'), sortKey: 'status', card: 'badge', cell: (r) => <StatusBadge status={r.status} />, value: (r) => r.status },
        { key: 'source', header: t('lab.f.source'), show: 'lg', cell: (r) => (r.source ? t(`lab.source.${r.source}` as 'lab.source.manual') : ''), value: (r) => r.source ?? '' },
        { key: 'entered', header: t('lab.f.entered'), sortKey: 'entered_at', show: 'xl', cell: (r) => formatDate(r.entered_at, true), value: (r) => formatDate(r.entered_at, true) },
    ], [t]);
    return (
        <AppLayout title={t('lab.results.title')}>
            <DataList<Row> id="results-history" title={t('lab.results.title')} list={list} rows={results.data} meta={results} rowKey={(r) => r.id} rowHref={(r) => `/lab/orders/${r.order_id}/results`} searchKey="order_no" searchPlaceholder={t('lab.f.orderNo')} quickKey="status" filters={filters} columns={columns} />
        </AppLayout>
    );
}
