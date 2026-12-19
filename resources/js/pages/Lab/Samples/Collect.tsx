import { useCallback, useEffect, useMemo, useState } from 'react';
import { Home, MapPin, Phone } from 'lucide-react';
import { SamplesTabs } from '@/components/lab/SamplesTabs';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { useConfirm } from '@/components/form';
import { Badge, Button, Card, EmptyState, Tabs, useToast } from '@/components/ui';
import { PriorityBadge, StatusBadge, useLabError } from '@/components/lab/badges';
import { ScanInput } from '@/components/lab/ScanInput';
import { useSampleActions } from '@/components/lab/sampleActions';
import { useI18n } from '@/lib/i18n';
import { api } from '@/lib/http';
import { formatDate } from '@/lib/format';
import type { HomeVisit, RejectionReason, SampleRow } from '@/lib/lab/types';

interface Scanned {
    sample: { id: string; barcode: string; status: string };
    order: { order_no: string; priority: string; patient_name: string; mrn: string; sex: string };
    tests: Array<{ order_item_id: string; name: string; code: string }>;
}

const TABS = ['tubes', 'home'] as const;
type Tab = (typeof TABS)[number];
const DEFAULTS = { sort: '-created_at' };
const INITIAL = { filters: { waiting_collect: '1' }, sort: '-created_at', page: 1, perPage: null, include: [] as string[] };

/** Phlebotomist desk: scan or pick a tube, confirm the patient, collect; reject with a reason; home-visit round. */
export default function Collect() {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const confirm = useConfirm();
    const [tab, setTab] = useState<Tab>('tubes');
    const [reasons, setReasons] = useState<RejectionReason[]>([]);
    const [mode, setMode] = useState('auto');
    const [scanned, setScanned] = useState<Scanned | null>(null);
    const [scanBusy, setScanBusy] = useState(false);
    const list = useFetchList<SampleRow>('/lab/samples', { dataKey: 'samples', defaults: DEFAULTS, initialQuery: INITIAL });
    const [visits, setVisits] = useState<HomeVisit[] | null>(null);
    const [visitError, setVisitError] = useState<string | null>(null);

    const loadVisits = useCallback(() => {
        api.get<{ data: HomeVisit[] }>('/lab/home-visits', { 'filter[open]': 1, sort: 'slot_start' })
            .then((r) => setVisits(r.data))
            .catch((e: unknown) => setVisitError(err(e)));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);
    useEffect(() => {
        api.get<{ rejection_reasons: RejectionReason[]; numbering_mode?: string }>('/lab/samples', { per_page: 1 }).then((r) => { setReasons(r.rejection_reasons); setMode(r.numbering_mode ?? 'auto'); }).catch(() => undefined);
        loadVisits();
    }, [loadVisits]);

    const actions = useSampleActions(reasons, () => {
        list.reload();
        setScanned(null);
    }, mode);

    const scan = async (code: string) => {
        setScanBusy(true);
        try {
            const r = await api.get<{ data: Scanned }>('/lab/samples/scan', { barcode: code });
            setScanned(r.data);
        } catch (e) {
            setScanned(null);
            toast.error(err(e));
        } finally {
            setScanBusy(false);
        }
    };

    const visitAction = async (v: HomeVisit, verb: 'start' | 'complete' | 'fail') => {
        let body: { reason: string } | undefined;
        if (verb === 'fail') {
            const r = await confirm({ title: t('lab.visit.failTitle'), danger: true, reason: { required: true, label: t('lab.visit.failReason') } });
            if (!r.confirmed) return;
            body = { reason: r.reason };
        }
        try {
            await api.post(`/lab/home-visits/${v.id}/${verb}`, body);
            toast.success(t(`lab.visit.done.${verb}` as 'lab.visit.done.start'));
            loadVisits();
            list.reload();
        } catch (e) {
            toast.error(err(e));
        }
    };

    const filters = useMemo<FilterDef[]>(() => [
        { key: 'patient_name', type: 'text', label: t('lab.f.patient') },
        { key: 'order_no', type: 'text', label: t('lab.f.orderNo') },
        { key: 'priority', type: 'select', label: t('lab.f.priority'), options: [{ value: '', label: t('lab.f.any') }, ...(['routine', 'urgent', 'stat'] as const).map((p) => ({ value: p, label: t(`lab.priority.${p}`) }))] },
        { key: 'waiting_collect', type: 'boolean', label: t('lab.samples.view.waiting_collect'), trueLabel: t('lab.samples.view.waiting_collect') },
    ], [t]);

    const columns = useMemo<DataListColumn<SampleRow>[]>(() => [
        { key: 'barcode', header: t('lab.f.barcode'), required: true, card: 'title', cell: (s) => <span className="ltr-iso font-mono font-medium">{s.barcode}</span>, value: (s) => s.barcode },
        { key: 'patient', header: t('lab.f.patient'), card: 'subtitle', cell: (s) => s.patient_name, value: (s) => s.patient_name, printWidth: 2 },
        { key: 'order', header: t('lab.f.orderNo'), cell: (s) => <span className="ltr-iso">{s.order_no}</span>, value: (s) => s.order_no },
        { key: 'type', header: t('lab.f.sampleType'), cell: (s) => s.sample_type, value: (s) => s.sample_type },
        { key: 'priority', header: t('lab.f.priority'), card: 'badge', cell: (s) => <PriorityBadge priority={s.priority} />, value: (s) => s.priority },
        {
            key: 'actions', header: t('lab.f.actions'), align: 'end', required: true, value: () => '',
            cell: (s) => (
                <span className="no-print inline-flex gap-1.5">
                    <Button size="sm" variant="primary" onClick={() => void actions.collect(s)} data-testid={`collect-${s.barcode}`}>{mode === 'manual' && s.barcode.startsWith('TMP-') ? t('lab.collect.barcode') : t('lab.sample.collect')}</Button>
                    {mode === 'auto_or_scan' ? <Button size="sm" variant="secondary" onClick={() => actions.collectScanned(s)} data-testid={`scan-collect-${s.barcode}`}>{t('lab.collect.withBarcode')}</Button> : null}
                    <Button size="sm" variant="ghost" onClick={() => actions.reject(s)}>{t('lab.sample.reject')}</Button>
                </span>
            ),
        },
    ], [t, actions, mode]);

    return (
        <AppLayout title={t('lab.collect.title')} wide>
            <SamplesTabs active="collect" />
            <Card className="mb-4 p-4">
                <ScanInput label={t('lab.collect.scan')} onScan={scan} busy={scanBusy} />
                {scanned ? (
                    <div className="mt-4 rounded-xl bg-surface-2 p-4" data-testid="scanned-card">
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="text-[17px] font-semibold">{scanned.order.patient_name}</span>
                            <span className="ltr-iso text-[13px] text-ink-2">{scanned.order.mrn}</span>
                            <PriorityBadge priority={scanned.order.priority} />
                            <StatusBadge status={scanned.sample.status} />
                        </div>
                        <p className="mt-1 text-[13px] text-ink-2"><span className="ltr-iso font-mono">{scanned.sample.barcode}</span> · <span className="ltr-iso">{scanned.order.order_no}</span> · {scanned.tests.map((x) => x.name).join(', ')}</p>
                        <p className="mt-2 text-[13px] font-medium text-ink-2">{t('lab.collect.confirmId')}</p>
                        <div className="mt-3 flex flex-wrap gap-2">
                            {scanned.sample.status === 'pending' ? <Button variant="primary" onClick={() => void actions.collect(scanned.sample)} data-testid="scan-collect">{t('lab.sample.collect')}</Button> : <Badge tone="neutral">{t('lab.collect.notPending')}</Badge>}
                            {['pending', 'collected'].includes(scanned.sample.status) ? <Button onClick={() => actions.reject(scanned.sample)}>{t('lab.sample.reject')}</Button> : null}
                            <Button variant="ghost" onClick={() => setScanned(null)}>{t('common.dismiss')}</Button>
                        </div>
                    </div>
                ) : null}
            </Card>

            <div className="mb-4"><Tabs items={[{ key: 'tubes', label: t('lab.collect.tabTubes'), count: list.meta?.total }, { key: 'home', label: t('lab.collect.tabHome'), count: visits?.length }]} value={tab} onChange={setTab} /></div>

            {tab === 'tubes' ? (
                <DataList<SampleRow> id="collect" title={t('lab.collect.title')} list={list} rows={list.rows} meta={list.meta} rowKey={(s) => s.id} searchKey="patient_name" filters={filters} columns={columns} error={list.error?.message} emptyTitle={t('lab.collect.empty')} />
            ) : visitError ? (
                <p role="alert" className="text-danger">{visitError}</p>
            ) : visits && visits.length === 0 ? (
                <Card><EmptyState icon={Home} title={t('lab.visit.empty')} /></Card>
            ) : (
                <ul className="grid gap-3 md:grid-cols-2 xl:grid-cols-3" data-testid="visit-list">
                    {(visits ?? []).map((v) => (
                        <li key={v.id}>
                            <Card className="flex h-full flex-col gap-2 p-4">
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="font-semibold">{v.patient_name}</span>
                                    <PriorityBadge priority={v.priority} />
                                    <StatusBadge status={v.status} />
                                </div>
                                <p className="flex items-start gap-1.5 text-[14px] text-ink-2"><MapPin className="mt-0.5 size-4 shrink-0" aria-hidden />{v.address}{v.city ? `, ${v.city}` : ''}</p>
                                {v.contact_phone ? <p className="flex items-center gap-1.5 text-[14px] text-ink-2"><Phone className="size-4" aria-hidden /><a className="ltr-iso text-accent" href={`tel:${v.contact_phone}`}>{v.contact_phone}</a></p> : null}
                                <p className="text-[13px] text-ink-3">{formatDate(v.scheduled_date)}{v.slot_start ? ` · ${v.slot_start.slice(0, 5)}${v.slot_end ? `–${v.slot_end.slice(0, 5)}` : ''}` : ''} · {t('lab.visit.tubes', { n: Number(v.tubes_pending) })}</p>
                                <div className="mt-auto flex flex-wrap gap-2 pt-2">
                                    {v.status !== 'en_route' ? <Button size="sm" onClick={() => void visitAction(v, 'start')}>{t('lab.visit.start')}</Button> : null}
                                    <Button size="sm" variant="primary" onClick={() => void visitAction(v, 'complete')} data-testid="visit-complete">{t('lab.visit.complete')}</Button>
                                    <Button size="sm" variant="ghost" onClick={() => void visitAction(v, 'fail')}>{t('lab.visit.fail')}</Button>
                                </div>
                            </Card>
                        </li>
                    ))}
                </ul>
            )}
            {actions.dialog}
        </AppLayout>
    );
}
