import { useMemo, useState } from 'react';
import { PackageMinus, ShieldAlert } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { FormAlert, useApiForm } from '@/components/form';
import { Badge, Button, Input, Select, Sheet, useToast } from '@/components/ui';
import { InventoryNav } from '@/components/admin/InventoryNav';
import { A, trimNumber } from '@/lib/admin/api';
import { api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { formatDate } from '@/lib/format';

interface Batch { id: string; item: string; sku: string; uom: string; branch: string; batch_no: string; expiry_date: string | null; quantity_received: string; quantity_on_hand: string; is_quarantined: boolean; expired: boolean }

export default function Batches() {
    const { t } = useI18n();
    const { can } = usePermission();
    const toast = useToast();
    const defaults = useMemo(() => ({ sort: 'expiry_date' }), []);
    const list = useFetchList<Batch>(`${A}/inventory/batches`, { defaults });
    const [adj, setAdj] = useState<Batch | null>(null);
    const filters: FilterDef[] = [
        { key: 'state', type: 'select', label: t('ad.status'), options: [{ value: 'usable', label: t('ad.inv.usable') }, { value: 'expiring', label: t('ad.inv.st.expiring') }, { value: 'expired', label: t('ad.inv.expired') }, { value: 'quarantined', label: t('ad.inv.quarantined') }] },
        { key: 'expiry', type: 'dateRange', label: t('ad.f.expiry'), fromKey: 'expiry_from', toKey: 'expiry_to' },
        { key: 'has_stock', type: 'boolean', label: t('ad.inv.hasStock') },
    ];
    const columns: DataListColumn<Batch>[] = [
        { key: 'item', header: t('ad.test.item'), required: true, card: 'title', cell: (r) => <span><span className="font-medium">{r.item}</span> <span className="ltr-iso text-ink-3">{r.sku}</span></span>, value: (r) => r.item },
        { key: 'batch', header: t('ad.inv.batchNo'), sortKey: 'batch_no', required: true, card: 'subtitle', cell: (r) => <span className="ltr-iso">{r.batch_no}</span>, value: (r) => r.batch_no },
        { key: 'exp', header: t('ad.f.expiry'), sortKey: 'expiry_date', cell: (r) => (r.expiry_date ? <span className={r.expired ? 'font-medium text-danger' : undefined}>{formatDate(r.expiry_date)}</span> : ''), value: (r) => r.expiry_date ?? '' },
        { key: 'recv', header: t('ad.inv.received'), align: 'end', show: 'lg', cell: (r) => <span className="tabular-nums">{trimNumber(r.quantity_received)}</span>, value: (r) => trimNumber(r.quantity_received) },
        { key: 'on', header: t('ad.inv.onHand'), sortKey: 'quantity_on_hand', align: 'end', cell: (r) => <span className="tabular-nums">{trimNumber(r.quantity_on_hand)} {r.uom}</span>, value: (r) => trimNumber(r.quantity_on_hand) },
        { key: 'branch', header: t('ad.f.branch'), show: 'xl', cell: (r) => r.branch, value: (r) => r.branch },
        { key: 'st', header: t('ad.status'), card: 'badge', cell: (r) => (r.is_quarantined ? <Badge tone="warning">{t('ad.inv.quarantined')}</Badge> : r.expired ? <Badge tone="danger">{t('ad.inv.expired')}</Badge> : <Badge tone="success">{t('ad.inv.usable')}</Badge>), value: (r) => (r.is_quarantined ? t('ad.inv.quarantined') : r.expired ? t('ad.inv.expired') : t('ad.inv.usable')) },
    ];
    const toggleQ = async (b: Batch) => {
        try { await api.post(`${A}/inventory/batches/${b.id}/quarantine`, { on: !b.is_quarantined }); toast.success(t('ad.saved')); list.reload(); } catch (e) { toast.error(e instanceof Error ? e.message : t('common.error')); }
    };
    return (
        <AppLayout title={t('ad.inv.batches')}>
            <InventoryNav />
            <DataList<Batch> id="inv-batches" title={t('ad.inv.batches')} list={list} rows={list.rows} meta={list.meta} error={list.error?.message ?? null} rowKey={(r) => r.id} filters={filters} quickKey="state" columns={columns} searchKey="search"
                rowActions={can('stock.issue') || can('stock.adjust') ? (r) => [
                    { key: 'use', label: t('mc.inv.use'), icon: <PackageMinus className="size-4 text-ink-3" aria-hidden />, onClick: () => setAdj(r), hidden: !can('stock.issue') },
                    { key: 'hold', label: r.is_quarantined ? t('ad.inv.release') : t('ad.inv.quarantine'), icon: <ShieldAlert className="size-4 text-ink-3" aria-hidden />, onClick: () => void toggleQ(r), hidden: !can('stock.adjust') },
                ] : undefined}
                onRowClick={can('stock.issue') ? (r) => setAdj(r) : undefined} emptyTitle={t('ad.inv.noBatches')} />
            {adj ? <AdjustSheet batch={adj} onClose={() => setAdj(null)} onDone={() => { setAdj(null); list.reload(); }} /> : null}
        </AppLayout>
    );
}

function AdjustSheet({ batch, onClose, onDone }: { batch: Batch; onClose: () => void; onDone: () => void }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const toast = useToast();
    const form = useApiForm<Record<string, unknown>>({ type: 'issue', quantity: '', direction: '-1', note: '' });
    const type = String(form.data.type);
    const types = [{ value: 'issue', label: t('ad.inv.mv.issue') }, ...(can('stock.adjust') ? [{ value: 'wastage', label: t('ad.inv.mv.wastage') }, { value: 'adjustment', label: t('ad.inv.mv.adjustment') }, { value: 'supplier_return', label: t('ad.inv.mv.supplier_return') }] : [])];
    const save = async () => {
        try {
            await form.submit('POST', `${A}/inventory/batches/${batch.id}/adjust`, { quantity: Number(form.data.quantity), direction: type === 'adjustment' ? Number(form.data.direction) : undefined, note: form.data.note || undefined });
            toast.success(t('ad.saved'));
            onDone();
        } catch { /* in form */ }
    };
    return (
        <Sheet open onClose={onClose} title={`${batch.item} · ${batch.batch_no}`} description={t('ad.inv.adjustHint', { qty: `${trimNumber(batch.quantity_on_hand)} ${batch.uom}` })}
            footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={form.processing} onClick={() => void save()}>{t('common.save')}</Button></>}>
            <form className="flex flex-col gap-4" noValidate onSubmit={(e) => { e.preventDefault(); void save(); }}>
                <FormAlert message={form.formError} />
                <Select label={t('ad.inv.mvType')} value={type} onChange={(e) => form.set('type', e.target.value)} options={types} />
                {type === 'adjustment' ? <Select label={t('ad.inv.direction')} value={String(form.data.direction)} onChange={(e) => form.set('direction', e.target.value)} options={[{ value: '1', label: t('ad.inv.dirAdd') }, { value: '-1', label: t('ad.inv.dirRemove') }]} /> : null}
                <Input label={t('ad.inv.quantity')} type="number" step="any" min="0" required value={String(form.data.quantity)} error={form.errors.quantity} onChange={(e) => form.set('quantity', e.target.value)} />
                <Input label={t('ad.inv.note')} required={type === 'adjustment' || type === 'wastage'} value={String(form.data.note)} error={form.errors.note} onChange={(e) => form.set('note', e.target.value)} hint={type === 'adjustment' || type === 'wastage' ? t('ad.inv.noteHint') : undefined} />
                <button type="submit" className="sr-only" tabIndex={-1}>{t('common.save')}</button>
            </form>
        </Sheet>
    );
}
