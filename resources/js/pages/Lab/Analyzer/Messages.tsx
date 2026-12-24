import { useEffect, useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { ImageOff } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { AnalyzerTabs } from '@/components/lab/AnalyzerTabs';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Badge, Button, Card, EmptyState, Sheet, Skeleton, Tabs, useToast } from '@/components/ui';
import { ImageStrip, type SheetImage } from '@/components/lab/AnalyzerImages';
import { OrderPicker, type OrderChoice } from '@/components/lab/OrderPicker';
import { useLabError } from '@/components/lab/badges';
import { useConfirm } from '@/components/form';
import { usePermission } from '@/lib/permissions';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { api } from '@/lib/http';
import { formatDate } from '@/lib/format';
import type { Paginated } from '@/types/shared';

interface Msg {
    id: string;
    protocol: string;
    sample_barcode: string | null;
    run_id: string | null;
    status: string;
    mode_applied: string | null;
    results_created: number;
    results_queued: number;
    images_stored: number;
    images_rejected: number;
    error: string | null;
    received_at: string;
}

interface Detail extends Msg {
    instrument: string | null;
    payload: string;
    payload_truncated: boolean;
    can_reprocess: boolean;
    images: Array<{ id: string; kind: string; label: string | null; match_status: string; barcode: string | null; print_on_report: boolean; thumb_url: string; url: string }>;
}

interface Pic { id: string; kind: string; label: string | null; match_status: string; barcode: string | null; print_on_report: boolean; thumb_url: string | null; url: string | null; created_at: string; order_id: string | null }

const STATUSES = ['received', 'processed', 'partial', 'failed', 'duplicate', 'discarded'] as const;
const ONLY = ['messages'];
const DEFAULTS = { sort: '-received_at' };

export default function AnalyzerMessages({ messages }: { messages: Paginated<Msg> }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const [tab, setTab] = useState<'messages' | 'pictures'>('messages');
    return (
        <AppLayout title={t('lab.analyzer.messages')}>
            <AnalyzerTabs />
            <div className="no-print mb-4"><Tabs items={[{ key: 'messages' as const, label: t('an.msg.tabMessages') }, { key: 'pictures' as const, label: t('an.msg.tabPictures') }]} value={tab} onChange={setTab} /></div>
            {tab === 'messages' ? <MessageList messages={messages} /> : <Pictures canLink={can('analyzer.review')} />}
        </AppLayout>
    );
}

function MessageList({ messages }: { messages: Paginated<Msg> }) {
    const { t } = useI18n();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const [open, setOpen] = useState<string | null>(null);
    const filters = useMemo<FilterDef[]>(() => [
        { key: 'sample_barcode', type: 'text', label: t('lab.f.barcode') },
        { key: 'protocol', type: 'select', label: t('lab.analyzer.protocol'), options: [{ value: '', label: t('lab.f.any') }, { value: 'hl7', label: 'HL7' }, { value: 'astm', label: 'ASTM' }, { value: 'file', label: 'CSV' }] },
        { key: 'status', type: 'select', label: t('lab.f.status'), options: STATUSES.map((s) => ({ value: s, label: t(`an.msg.s.${s}`) })) },
        { key: 'date', type: 'dateRange', label: t('lab.f.created'), fromKey: 'from', toKey: 'to' },
    ], [t]);
    const columns = useMemo<DataListColumn<Msg>[]>(() => [
        { key: 'at', header: t('lab.f.created'), required: true, card: 'title', cell: (m) => formatDate(m.received_at, true), value: (m) => formatDate(m.received_at, true) },
        { key: 'protocol', header: t('lab.analyzer.protocol'), cell: (m) => m.protocol.toUpperCase(), value: (m) => m.protocol },
        { key: 'barcode', header: t('lab.f.barcode'), card: 'subtitle', cell: (m) => <span className="ltr-iso font-mono">{m.sample_barcode ?? '–'}</span>, value: (m) => m.sample_barcode ?? '' },
        { key: 'mode', header: t('an.msg.mode'), show: 'lg', cell: (m) => (m.mode_applied ? t(`an.mode.${m.mode_applied}` as MessageKey) : ''), value: (m) => m.mode_applied ?? '' },
        { key: 'status', header: t('lab.f.status'), card: 'badge', cell: (m) => <Badge tone={m.status === 'failed' ? 'danger' : m.status === 'partial' ? 'warning' : 'neutral'}>{t(`an.msg.s.${m.status}` as MessageKey)}</Badge>, value: (m) => t(`an.msg.s.${m.status}` as MessageKey) },
        { key: 'created', header: t('lab.analyzer.created'), align: 'end', cell: (m) => m.results_created, value: (m) => m.results_created },
        { key: 'queued', header: t('lab.analyzer.queued'), align: 'end', cell: (m) => m.results_queued, value: (m) => m.results_queued },
        { key: 'pics', header: t('an.msg.pictures'), align: 'end', show: 'lg', cell: (m) => m.images_stored + m.images_rejected > 0 ? t('an.msg.picturesN', { n: m.images_stored, r: m.images_rejected }) : '–', value: (m) => m.images_stored },
        { key: 'error', header: t('lab.analyzer.error'), show: 'xl', cell: (m) => m.error ?? '', value: (m) => m.error ?? '', printWidth: 2 },
    ], [t]);
    return (
        <>
            <DataList<Msg> id="analyzer-messages" title={t('lab.analyzer.messages')} list={list} rows={messages.data} meta={messages} rowKey={(m) => m.id} searchKey="sample_barcode" searchPlaceholder={t('xfer.searchPh')} filters={filters} columns={columns} onRowClick={(m) => setOpen(m.id)} />
            {open ? <MessageDetail id={open} onClose={() => setOpen(null)} /> : null}
        </>
    );
}

function MessageDetail({ id, onClose }: { id: string; onClose: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const [d, setD] = useState<Detail | null>(null);
    const [busy, setBusy] = useState(false);
    const load = () => api.get<{ data: Detail }>(`/lab/analyzer/messages/${id}`).then((r) => setD(r.data)).catch((e) => toast.error(err(e)));
    // eslint-disable-next-line react-hooks/exhaustive-deps
    useEffect(() => { void load(); }, [id]);

    const reprocess = async () => {
        setBusy(true);
        try {
            await api.post(`/lab/analyzer/messages/${id}/reprocess`);
            toast.success(t('an.msg.reprocessed'));
            await load();
            router.reload({ only: ['messages'] });
        } catch (e) {
            toast.error(err(e));
        } finally {
            setBusy(false);
        }
    };
    const images: SheetImage[] = (d?.images ?? []).map((i) => ({ ...i, instrument: d?.instrument ?? null, width: null, height: null }));

    return (
        <Sheet open onClose={onClose} placement="center" title={t('an.msg.detail')} description={d ? `${d.instrument ?? ''} · ${formatDate(d.received_at, true)}` : undefined} footer={<><Button onClick={onClose}>{t('common.close')}</Button>{d?.can_reprocess ? <Button variant="primary" loading={busy} onClick={() => void reprocess()} data-testid="reprocess">{t('an.msg.reprocess')}</Button> : null}</>}>
            {d ? (
                <div className="flex w-full flex-col gap-4" data-testid="message-detail">
                    <dl className="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                        <div><dt className="text-ink-3">{t('lab.analyzer.protocol')}</dt><dd className="font-medium">{d.protocol.toUpperCase()}</dd></div>
                        <div><dt className="text-ink-3">{t('an.msg.mode')}</dt><dd className="font-medium">{d.mode_applied ? t(`an.mode.${d.mode_applied}` as MessageKey) : '–'}</dd></div>
                        <div><dt className="text-ink-3">{t('lab.analyzer.created')} / {t('lab.analyzer.queued')}</dt><dd className="font-medium tabular-nums">{d.results_created} / {d.results_queued}</dd></div>
                        <div><dt className="text-ink-3">{t('lab.f.barcode')}</dt><dd className="ltr-iso font-mono">{d.sample_barcode ?? '–'}</dd></div>
                    </dl>
                    {d.error ? <p role="alert" className="rounded-lg bg-danger-soft px-3 py-2 text-[13px] text-danger">{d.error}</p> : null}
                    {images.length > 0 ? <div className="overflow-hidden rounded-xl border border-line"><ImageStrip images={images} canEdit={false} testId="message-images" /></div> : null}
                    <div>
                        <p className="mb-1 text-[13px] font-semibold text-ink-2">{t('an.msg.payload')}</p>
                        <pre className="ltr-iso max-h-72 overflow-auto rounded-lg bg-surface-2 p-3 font-mono text-[12px] leading-snug break-all whitespace-pre-wrap" data-testid="payload">{d.payload.replace(/\r/g, '\n')}</pre>
                        {d.payload_truncated ? <p className="mt-1 text-[12px] text-ink-3">{t('an.msg.payloadCut')}</p> : null}
                    </div>
                </div>
            ) : <Skeleton className="h-40 w-full" />}
        </Sheet>
    );
}

/** Pictures that matched no sample / order: link each to the right order, or delete it. */
function Pictures({ canLink }: { canLink: boolean }) {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const confirm = useConfirm();
    const [rows, setRows] = useState<Pic[] | null>(null);
    const [target, setTarget] = useState<Pic | null>(null);
    const [choice, setChoice] = useState<OrderChoice | null>(null);
    const load = () => api.get<{ data: Pic[] }>('/lab/analyzer/images', { 'filter[match_status]': 'unmatched', per_page: 60 }).then((r) => setRows(r.data)).catch((e) => toast.error(err(e)));
    useEffect(() => { void load(); // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const link = async () => {
        if (!target || !choice) return;
        try {
            await api.patch(`/lab/analyzer/images/${target.id}`, { order_id: choice.orderId, order_item_id: choice.orderItemId });
            toast.success(t('an.img.linked'));
            setTarget(null);
            setChoice(null);
            await load();
        } catch (e) {
            toast.error(err(e));
        }
    };
    const remove = async (p: Pic) => {
        const c = await confirm({ title: t('an.img.deleteTitle'), danger: true, confirmLabel: t('an.img.delete') });
        if (!c.confirmed) return;
        try { await api.delete(`/lab/analyzer/images/${p.id}`); toast.success(t('an.img.deleted')); await load(); } catch (e) { toast.error(err(e)); }
    };

    return (
        <section aria-label={t('an.img.unmatched')} data-testid="unmatched-pictures">
            {rows === null ? <Skeleton className="h-40 w-full" /> : rows.length === 0 ? <Card><EmptyState icon={ImageOff} title={t('an.img.none')} /></Card> : (
                <>
                <p className="mb-3 px-1 text-[13px] text-ink-2">{t('an.img.unmatchedHint')}</p>
                <ul className="grid grid-cols-[repeat(auto-fill,minmax(190px,1fr))] gap-3">
                    {rows.map((p) => (
                        <li key={p.id} className="flex flex-col gap-2 rounded-xl border border-line bg-surface p-3" data-testid="unmatched-picture">
                            <div className="h-28 overflow-hidden rounded-lg bg-white">{p.thumb_url ? <img src={p.thumb_url} alt={p.label ?? t(`an.kind.${p.kind}` as MessageKey)} className="size-full object-contain" /> : null}</div>
                            <p className="text-[13px] font-medium text-ink">{p.kind === 'other' ? (p.label ?? t('an.kind.other')) : t(`an.kind.${p.kind}` as MessageKey)}</p>
                            <p className="text-[12px] text-ink-3">{t('an.img.barcode')}: <span className="ltr-iso font-mono">{p.barcode ?? '–'}</span></p>
                            {canLink ? <div className="mt-auto flex flex-wrap gap-2"><Button size="sm" onClick={() => { setTarget(p); setChoice(null); }} data-testid="link-picture">{t('an.img.link')}</Button><Button size="sm" variant="ghost" onClick={() => void remove(p)}>{t('an.img.delete')}</Button></div> : null}
                        </li>
                    ))}
                </ul>
                </>
            )}
            <Sheet open={target !== null} onClose={() => setTarget(null)} placement="center" title={t('an.img.link')} footer={<><Button onClick={() => setTarget(null)}>{t('common.cancel')}</Button><Button variant="primary" disabled={!choice} onClick={() => void link()} data-testid="link-confirm">{t('an.img.link')}</Button></>}>
                <div className="w-[min(90vw,520px)]"><OrderPicker requireLine={false} value={choice} onChange={setChoice} /></div>
            </Sheet>
        </section>
    );
}
