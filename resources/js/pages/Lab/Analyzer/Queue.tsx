import { useEffect, useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { Ban } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { AnalyzerTabs } from '@/components/lab/AnalyzerTabs';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { AsyncSelect, endpointLoader, useConfirm, type AsyncOption } from '@/components/form';
import { Badge, Button, Sheet, useToast } from '@/components/ui';
import { OrderPicker, type OrderChoice } from '@/components/lab/OrderPicker';
import { StatusBadge, useLabError } from '@/components/lab/badges';
import { usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { api } from '@/lib/http';
import { formatDate } from '@/lib/format';
import type { Paginated } from '@/types/shared';

interface Item {
    id: string;
    analyzer_code: string;
    value_text: string | null;
    unit: string | null;
    raw_flag: string | null;
    reason: string;
    status: string;
    created_at: string;
    instrument: string | null;
    barcode: string | null;
    parameter_name: string | null;
    parameter_id: string | null;
    sample_id: string | null;
}

const ONLY = ['items'];
const DEFAULTS = { sort: 'created_at' };
const paramLoader = endpointLoader<{ id: string; name: string; code: string; test: string }>('/lab/analyzer/parameters', (p) => ({ value: p.id, label: p.name, description: `${p.test} · ${p.code}` }));

/** Machine values that need a person: accept (optionally remembering the code mapping) or reject with a reason. */
export default function AnalyzerQueue({ items }: { items: Paginated<Item> }) {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const confirm = useConfirm();
    const { can } = usePermission();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const [target, setTarget] = useState<Item | null>(null);
    const [param, setParam] = useState<AsyncOption | null>(null);
    const [remember, setRemember] = useState(true);
    const [line, setLine] = useState<OrderChoice | null>(null);
    const [busy, setBusy] = useState(false);
    const needsLine = target !== null && target.sample_id === null;

    useEffect(() => {
        if (window.location.search === '') list.setFilters({ status: 'pending' });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const accept = async () => {
        if (!target) return;
        if (needsLine && !line?.orderItemId) {
            toast.error(t('an.pick.required'));
            return;
        }
        setBusy(true);
        try {
            const r = await api.post<{ data: { conflict?: boolean } }>(`/lab/analyzer/queue/${target.id}/accept`, { parameter_id: param?.value ?? target.parameter_id ?? undefined, order_item_id: line?.orderItemId ?? undefined, remember_mapping: remember && Boolean(param) });
            toast.success(r.data.conflict ? t('an.pick.both') : t('lab.analyzer.accepted'));
            setTarget(null);
            setParam(null);
            setLine(null);
            router.reload({ only: ONLY });
        } catch (e) {
            toast.error(err(e));
        } finally {
            setBusy(false);
        }
    };

    const reject = async (i: Item) => {
        const r = await confirm({ title: t('lab.analyzer.rejectTitle'), danger: true, reason: { required: true } });
        if (!r.confirmed) return;
        try {
            await api.post(`/lab/analyzer/queue/${i.id}/reject`, { reason: r.reason });
            toast.success(t('lab.analyzer.rejected'));
            router.reload({ only: ONLY });
        } catch (e) {
            toast.error(err(e));
        }
    };

    const filters = useMemo<FilterDef[]>(() => [
        { key: 'analyzer_code', type: 'text', label: t('lab.analyzer.code') },
        { key: 'status', type: 'select', label: t('lab.f.status'), options: (['pending', 'accepted', 'rejected'] as const).map((v) => ({ value: v, label: t(`lab.analyzer.tab.${v}`) })) },
        { key: 'reason', type: 'select', label: t('lab.analyzer.reason'), options: [{ value: '', label: t('lab.f.any') }, ...['awaiting_review', 'unmapped_code', 'unmatched_sample', 'flagged', 'out_of_range', 'delta_fail', 'duplicate', 'invalid_value'].map((r) => ({ value: r, label: t(`lab.analyzer.r.${r}` as 'lab.analyzer.r.flagged') }))] },
        { key: 'date', type: 'dateRange', label: t('lab.f.created'), fromKey: 'from', toKey: 'to' },
    ], [t]);

    const columns = useMemo<DataListColumn<Item>[]>(() => [
        { key: 'barcode', header: t('lab.f.barcode'), required: true, card: 'title', cell: (i) => <span className="ltr-iso font-mono">{i.barcode ?? '–'}</span>, value: (i) => i.barcode ?? '' },
        { key: 'instrument', header: t('lab.analyzer.instrument'), cell: (i) => i.instrument ?? '', value: (i) => i.instrument ?? '' },
        { key: 'code', header: t('lab.analyzer.code'), card: 'subtitle', cell: (i) => <span className="ltr-iso font-mono">{i.analyzer_code}</span>, value: (i) => i.analyzer_code },
        { key: 'parameter', header: t('lab.col.parameter'), cell: (i) => i.parameter_name ?? <span className="text-ink-3">{t('lab.analyzer.unmapped')}</span>, value: (i) => i.parameter_name ?? '' },
        { key: 'value', header: t('lab.col.result'), cell: (i) => <b className="tabular-nums">{i.value_text} {i.unit ?? ''}</b>, value: (i) => `${i.value_text ?? ''} ${i.unit ?? ''}` },
        { key: 'reason', header: t('lab.analyzer.reason'), card: 'badge', cell: (i) => <Badge tone="warning">{t(`lab.analyzer.r.${i.reason}` as 'lab.analyzer.r.flagged')}</Badge>, value: (i) => i.reason },
        { key: 'status', header: t('lab.f.status'), cell: (i) => <StatusBadge status={i.status} />, value: (i) => i.status },
        { key: 'at', header: t('lab.f.created'), show: 'xl', sortKey: 'created_at', cell: (i) => formatDate(i.created_at, true), value: (i) => formatDate(i.created_at, true) },
        {
            key: 'actions', header: t('lab.f.nextStep'), align: 'end', required: true, value: () => '',
            cell: (i) => i.status === 'pending' && can('analyzer.review') ? (
                <span className="no-print"><Button size="sm" onClick={() => { setTarget(i); setParam(null); setLine(null); }}>{t('lab.analyzer.accept')}</Button></span>
            ) : null,
        },
        // eslint-disable-next-line react-hooks/exhaustive-deps
    ], [t, can]);

    return (
        <AppLayout title={t('nav.i.analyzer')}>
            <AnalyzerTabs />
            <DataList<Item>
                id="analyzer-queue" title={t('lab.analyzer.title')} list={list} rows={items.data} meta={items} rowKey={(i) => i.id}
                searchKey="analyzer_code" searchPlaceholder={t('lab.analyzer.code')} quickKey="status"
                rowActions={(i) => [{ key: 'reject', label: t('lab.analyzer.reject'), icon: <Ban className="size-4" aria-hidden />, danger: true, onClick: () => void reject(i), hidden: i.status !== 'pending' || !can('analyzer.review') }]}
                filters={filters} columns={columns} emptyTitle={t('lab.analyzer.empty')}
            />
            <Sheet
                open={target !== null} onClose={() => setTarget(null)} placement="center" title={t('lab.analyzer.acceptTitle')} description={target ? `${target.analyzer_code} = ${target.value_text ?? ''} ${target.unit ?? ''}` : undefined}
                footer={<><Button onClick={() => setTarget(null)}>{t('common.cancel')}</Button><Button variant="primary" loading={busy} onClick={() => void accept()}>{t('lab.analyzer.accept')}</Button></>}
            >
                <div className="flex flex-col gap-3">
                    {target?.parameter_name ? <p className="text-sm text-ink-2">{t('lab.analyzer.mappedTo', { name: target.parameter_name })}</p> : null}
                    <AsyncSelect label={t('lab.analyzer.pickParameter')} value={param} onChange={setParam} loader={paramLoader} hint={t('lab.analyzer.pickHint')} />
                    {needsLine ? <div className="rounded-xl bg-surface-2 p-3"><p className="mb-2 text-[13px] font-semibold text-ink">{t('an.pick.title')}</p><OrderPicker parameterId={param?.value ?? target?.parameter_id ?? null} requireLine value={line} onChange={setLine} /></div> : null}
                    <label className="inline-flex items-center gap-2.5 text-sm"><input type="checkbox" checked={remember} onChange={(e) => setRemember(e.target.checked)} className="size-[18px] accent-[var(--accent)]" />{t('lab.analyzer.remember')}</label>
                </div>
            </Sheet>
        </AppLayout>
    );
}
