import { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Button, Tabs, Card, useToast } from '@/components/ui';
import { PriorityBadge, StatusBadge, useLabError } from '@/components/lab/badges';
import { ScanInput } from '@/components/lab/ScanInput';
import { SamplesTabs } from '@/components/lab/SamplesTabs';
import { useSampleActions } from '@/components/lab/sampleActions';
import { Can, usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { api } from '@/lib/http';
import { formatDate } from '@/lib/format';
import type { Paginated } from '@/types/shared';
import type { RejectionReason, SampleRow } from '@/lib/lab/types';

interface Props {
    samples: Paginated<SampleRow>;
    rejection_reasons: RejectionReason[];
    numbering_mode?: string;
}

const ONLY = ['samples'];
const DEFAULTS = { sort: '-created_at' };
const VIEWS = ['waiting_receive', 'waiting_collect', 'all'] as const;
type View = (typeof VIEWS)[number];

/** Lab receiving: scan tubes in (bulk), plus every tube with its state. */
export default function SamplesIndex({ samples, rejection_reasons, numbering_mode }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const { can } = usePermission();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const [busy, setBusy] = useState(false);
    const [lastScan, setLastScan] = useState<{ ok: boolean; text: string } | null>(null);
    const actions = useSampleActions(rejection_reasons, () => router.reload({ only: ONLY }), numbering_mode);
    const view: View = list.query.filters.waiting_receive ? 'waiting_receive' : list.query.filters.waiting_collect ? 'waiting_collect' : 'all';

    const setView = (v: View) => {
        const next = { ...list.query.filters };
        delete next.waiting_receive;
        delete next.waiting_collect;
        if (v !== 'all') next[v] = '1';
        list.setFilters(next);
    };

    const scan = async (code: string) => {
        setBusy(true);
        try {
            const res = await api.post<{ data: { received: string[]; failed: Array<{ barcode: string; reason: string }> } }>('/lab/samples/receive-bulk', { barcodes: [code] });
            const fail = res.data.failed[0];
            if (fail) {
                const msg = t(`lab.err.${fail.reason}` as 'lab.err.not_found');
                setLastScan({ ok: false, text: `${code}: ${msg}` });
                toast.error(`${code}: ${msg}`);
            } else {
                setLastScan({ ok: true, text: t('lab.sample.received', { code }) });
                toast.success(t('lab.sample.received', { code }));
                router.reload({ only: ONLY });
            }
        } catch (e) {
            toast.error(err(e));
        } finally {
            setBusy(false);
        }
    };

    const filters = useMemo<FilterDef[]>(() => [
        { key: 'patient_name', type: 'text', label: t('lab.f.patient') },
        { key: 'barcode', type: 'text', label: t('lab.f.barcode') },
        { key: 'order_no', type: 'text', label: t('lab.f.orderNo') },
        { key: 'mrn', type: 'text', label: t('lab.f.mrn') },
        { key: 'status', type: 'select', label: t('lab.f.status'), options: [{ value: '', label: t('lab.f.any') }, ...['pending', 'collected', 'received', 'rejected'].map((s) => ({ value: s, label: t(`lab.status.${s}` as 'lab.status.pending') }))] },
        { key: 'priority', type: 'select', label: t('lab.f.priority'), options: [{ value: '', label: t('lab.f.any') }, ...(['routine', 'urgent', 'stat'] as const).map((p) => ({ value: p, label: t(`lab.priority.${p}`) }))] },
        { key: 'date', type: 'dateRange', label: t('lab.f.created'), fromKey: 'from', toKey: 'to' },
    ], [t]);

    const columns = useMemo<DataListColumn<SampleRow>[]>(() => [
        { key: 'barcode', header: t('lab.f.barcode'), sortKey: 'barcode', required: true, card: 'title', cell: (s) => <span className="ltr-iso font-mono font-medium">{s.barcode}</span>, value: (s) => s.barcode },
        { key: 'patient', header: t('lab.f.patient'), card: 'subtitle', cell: (s) => s.patient_name, value: (s) => s.patient_name, printWidth: 2 },
        { key: 'mrn', header: t('lab.f.mrn'), show: 'lg', cell: (s) => <span className="ltr-iso">{s.patient_mrn}</span>, value: (s) => s.patient_mrn },
        { key: 'order', header: t('lab.f.orderNo'), sortKey: 'order_no', cell: (s) => <span className="ltr-iso">{s.order_no}</span>, value: (s) => s.order_no },
        { key: 'type', header: t('lab.f.sampleType'), cell: (s) => s.sample_type, value: (s) => s.sample_type },
        { key: 'priority', header: t('lab.f.priority'), card: 'badge', cell: (s) => <PriorityBadge priority={s.priority} />, value: (s) => s.priority },
        { key: 'status', header: t('lab.f.status'), sortKey: 'status', cell: (s) => <StatusBadge status={s.status} />, value: (s) => s.status },
        { key: 'collected', header: t('lab.f.collectedAt'), sortKey: 'collected_at', show: 'xl', cell: (s) => formatDate(s.collected_at, true), value: (s) => formatDate(s.collected_at, true) },
        {
            key: 'actions', header: t('lab.f.actions'), align: 'end', required: true, card: 'meta', value: () => '',
            cell: (s) => (
                <span className="no-print inline-flex gap-1.5" onClick={(e) => e.stopPropagation()}>
                    {s.status === 'pending' && can('samples.collect') ? <Button size="sm" onClick={() => void actions.collect(s)}>{t('lab.sample.collect')}</Button> : null}
                    {s.status === 'collected' && can('samples.receive') ? <Button size="sm" variant="primary" onClick={() => void actions.receive(s)}>{t('lab.sample.receive')}</Button> : null}
                    {['pending', 'collected', 'received'].includes(s.status) && can('samples.edit_barcode') ? <Button size="sm" variant="ghost" onClick={() => actions.editBarcode(s)} data-testid={`edit-barcode-${s.barcode}`}>{t('lab.sample.editBarcode')}</Button> : null}
                    {['pending', 'collected'].includes(s.status) && can('samples.reject') ? <Button size="sm" variant="ghost" onClick={() => actions.reject(s)}>{t('lab.sample.reject')}</Button> : null}
                </span>
            ),
        },
    ], [t, can, actions]);

    return (
        <AppLayout title={t('nav.i.samples')} wide>
            <SamplesTabs active="tubes" />
            <Can perm="samples.receive">
                <Card className="mb-4 p-4">
                    <ScanInput label={t('lab.receive.scan')} onScan={scan} busy={busy} />
                    {lastScan ? <p role="status" className={`mt-2 text-sm font-medium ${lastScan.ok ? 'text-success' : 'text-danger'}`} data-testid="scan-result">{lastScan.text}</p> : null}
                </Card>
            </Can>
            <div className="mb-4"><Tabs items={VIEWS.map((v) => ({ key: v, label: t(`lab.samples.view.${v}` as 'lab.samples.view.all') }))} value={view} onChange={setView} /></div>
            <DataList<SampleRow>
                id="samples" title={t('nav.i.samples')} list={list} rows={samples.data} meta={samples} rowKey={(s) => s.id} searchKey="patient_name" filters={filters} columns={columns}
                emptyTitle={t('lab.samples.empty')}
            />
            {actions.dialog}
        </AppLayout>
    );
}
