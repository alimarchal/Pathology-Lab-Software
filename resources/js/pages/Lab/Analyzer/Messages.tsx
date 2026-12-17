import { useMemo } from 'react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Badge } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import type { Paginated } from '@/types/shared';

interface Msg {
    id: string;
    protocol: string;
    sample_barcode: string | null;
    run_id: string | null;
    status: string;
    results_created: number;
    results_queued: number;
    error: string | null;
    received_at: string;
}

const ONLY = ['messages'];
const DEFAULTS = { sort: '-received_at' };

export default function AnalyzerMessages({ messages }: { messages: Paginated<Msg> }) {
    const { t } = useI18n();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const filters = useMemo<FilterDef[]>(() => [
        { key: 'sample_barcode', type: 'text', label: t('lab.f.barcode') },
        { key: 'protocol', type: 'select', label: t('lab.analyzer.protocol'), options: [{ value: '', label: t('lab.f.any') }, { value: 'hl7', label: 'HL7' }, { value: 'astm', label: 'ASTM' }, { value: 'csv', label: 'CSV' }] },
        { key: 'status', type: 'text', label: t('lab.f.status') },
        { key: 'date', type: 'dateRange', label: t('lab.f.created'), fromKey: 'from', toKey: 'to' },
    ], [t]);
    const columns = useMemo<DataListColumn<Msg>[]>(() => [
        { key: 'at', header: t('lab.f.created'), required: true, card: 'title', cell: (m) => formatDate(m.received_at, true), value: (m) => formatDate(m.received_at, true) },
        { key: 'protocol', header: t('lab.analyzer.protocol'), cell: (m) => m.protocol.toUpperCase(), value: (m) => m.protocol },
        { key: 'barcode', header: t('lab.f.barcode'), card: 'subtitle', cell: (m) => <span className="ltr-iso font-mono">{m.sample_barcode ?? '–'}</span>, value: (m) => m.sample_barcode ?? '' },
        { key: 'status', header: t('lab.f.status'), card: 'badge', cell: (m) => <Badge tone={m.status === 'failed' ? 'danger' : m.status === 'partial' ? 'warning' : 'neutral'}>{m.status}</Badge>, value: (m) => m.status },
        { key: 'created', header: t('lab.analyzer.created'), align: 'end', cell: (m) => m.results_created, value: (m) => m.results_created },
        { key: 'queued', header: t('lab.analyzer.queued'), align: 'end', cell: (m) => m.results_queued, value: (m) => m.results_queued },
        { key: 'error', header: t('lab.analyzer.error'), show: 'lg', cell: (m) => m.error ?? '', value: (m) => m.error ?? '', printWidth: 2 },
    ], [t]);
    return (
        <AppLayout title={t('lab.analyzer.messages')} wide>
            <DataList<Msg> id="analyzer-messages" title={t('lab.analyzer.messages')} list={list} rows={messages.data} meta={messages} rowKey={(m) => m.id} filters={filters} columns={columns} />
        </AppLayout>
    );
}
