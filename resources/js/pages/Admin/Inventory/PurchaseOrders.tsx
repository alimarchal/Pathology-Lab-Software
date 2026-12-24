import { useEffect, useMemo, useState } from 'react';
import { Plus, Trash2 } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { AsyncSelect, FormAlert, MoneyInput, useConfirm } from '@/components/form';
import { Badge, Button, Input, Select, Sheet, Textarea, useToast } from '@/components/ui';
import { InventoryNav } from '@/components/admin/InventoryNav';
import { A, adminItemLoader, trimNumber, useLookup, type Envelope } from '@/lib/admin/api';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { useMoney } from '@/lib/counter';
import { formatDate } from '@/lib/format';
import type { Tone } from '@/components/ui';

interface Po { id: string; po_no: string; status: string; supplier: string; supplier_id: string; ordered_at: string | null; expected_at: string | null; total: string; lines_count: number }
interface Line { id?: string; item_id: string; item: string; uom?: string; qty_ordered: string; unit_cost: string; qty_received?: string }
interface Detail extends Po { notes: string | null; lines: Line[]; receipts: Array<{ id: string; grn_no: string; received_at: string; supplier_invoice_no: string | null }> }
const STATUSES = ['draft', 'sent', 'partially_received', 'received', 'cancelled'];
const TONE: Record<string, Tone> = { draft: 'neutral', sent: 'accent', partially_received: 'warning', received: 'success', cancelled: 'danger' };

export default function PurchaseOrders() {
    const { t } = useI18n();
    const { can } = usePermission();
    const money = useMoney();
    const defaults = useMemo(() => ({ sort: '-ordered_at' }), []);
    const list = useFetchList<Po>(`${A}/inventory/purchase-orders`, { defaults });
    const suppliers = useLookup('suppliers');
    const [open, setOpen] = useState<string | 'new' | null>(null);
    const filters: FilterDef[] = [
        { key: 'status', type: 'select', label: t('ad.status'), options: STATUSES.map((s) => ({ value: s, label: t(`ad.po.st.${s}` as MessageKey) })) },
        { key: 'supplier_id', type: 'select', label: t('ad.f.supplier'), options: suppliers.rows.map((s) => ({ value: s.id, label: s.name })) },
        { key: 'range', type: 'dateRange', label: t('ad.po.ordered'), fromKey: 'from', toKey: 'to' },
        { key: 'open', type: 'boolean', label: t('ad.po.onlyOpen') },
    ];
    const columns: DataListColumn<Po>[] = [
        { key: 'no', header: t('ad.po.no'), sortKey: 'po_no', required: true, card: 'title', cell: (r) => <span className="ltr-iso font-medium">{r.po_no}</span>, value: (r) => r.po_no },
        { key: 'sup', header: t('ad.f.supplier'), card: 'subtitle', cell: (r) => r.supplier, value: (r) => r.supplier },
        { key: 'ord', header: t('ad.po.ordered'), sortKey: 'ordered_at', show: 'lg', cell: (r) => (r.ordered_at ? formatDate(r.ordered_at) : ''), value: (r) => r.ordered_at ?? '' },
        { key: 'exp', header: t('ad.po.expected'), sortKey: 'expected_at', show: 'xl', cell: (r) => (r.expected_at ? formatDate(r.expected_at) : ''), value: (r) => r.expected_at ?? '' },
        { key: 'n', header: t('ad.po.lines'), align: 'end', show: 'lg', cell: (r) => r.lines_count, value: (r) => r.lines_count },
        { key: 'total', header: t('ad.po.total'), align: 'end', cell: (r) => money(r.total), value: (r) => trimNumber(r.total) },
        { key: 'st', header: t('ad.status'), sortKey: 'status', card: 'badge', cell: (r) => <Badge tone={TONE[r.status] ?? 'neutral'}>{t(`ad.po.st.${r.status}` as MessageKey)}</Badge>, value: (r) => r.status },
    ];
    return (
        <AppLayout title={t('nav.i.purchase_orders')} actions={can('purchase_orders.create') ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setOpen('new')} data-testid="po-new">{t('ad.new', { what: t('ad.n.po') })}</Button> : undefined}>
            <InventoryNav />
            <DataList<Po> id="inv-po" title={t('ad.inv.po')} list={list} rows={list.rows} meta={list.meta} error={list.error?.message ?? null} rowKey={(r) => r.id} filters={filters} quickKey="status" columns={columns} searchKey="po_no" onRowClick={(r) => setOpen(r.id)}
                emptyTitle={t('ad.po.empty')} emptyDescription={t('ad.po.emptyHint')} />
            {open ? <PoSheet key={open} id={open === 'new' ? null : open} onClose={() => setOpen(null)} onChanged={() => list.reload()} /> : null}
        </AppLayout>
    );
}

function PoSheet({ id, onClose, onChanged }: { id: string | null; onClose: () => void; onChanged: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const { can } = usePermission();
    const money = useMoney();
    const suppliers = useLookup('suppliers');
    const [po, setPo] = useState<Detail | null>(null);
    const [supplier, setSupplier] = useState('');
    const [expected, setExpected] = useState('');
    const [notes, setNotes] = useState('');
    const [lines, setLines] = useState<Line[]>([]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [formError, setFormError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [receiving, setReceiving] = useState<Record<string, { qty: string; batch_no: string; expiry_date: string }> | null>(null);
    const [invoice, setInvoice] = useState('');
    const draft = !id || po?.status === 'draft';

    const load = async () => {
        if (!id) return;
        const r = await api.get<{ data: Detail }>(`${A}/inventory/purchase-orders/${id}`);
        setPo(r.data);
        setSupplier(r.data.supplier_id);
        setExpected(r.data.expected_at ?? '');
        setNotes(r.data.notes ?? '');
        setLines(r.data.lines);
    };
    useEffect(() => { void load(); }, [id]); // eslint-disable-line react-hooks/exhaustive-deps

    const run = async (fn: () => Promise<unknown>, ok: string) => {
        setBusy(true);
        setErrors({});
        setFormError(null);
        try { await fn(); toast.success(ok); onChanged(); return true; } catch (e) {
            if (e instanceof HttpError && e.status === 422) { setErrors(e.firstErrors); setFormError(Object.keys(e.firstErrors).length ? t('ad.fixErrors') : e.message); } else setFormError(e instanceof Error ? e.message : t('common.error'));
            return false;
        } finally { setBusy(false); }
    };
    const body = () => ({ supplier_id: supplier, expected_at: expected || null, notes: notes || null, lines: lines.filter((l) => l.item_id).map((l) => ({ item_id: l.item_id, qty_ordered: Number(l.qty_ordered), unit_cost: Number(l.unit_cost || 0) })) });
    const save = async () => {
        const ok = await run(async () => (id ? api.patch(`${A}/inventory/purchase-orders/${id}`, body()) : api.post<Envelope<{ id: string }>>(`${A}/inventory/purchase-orders`, body())), t('ad.saved'));
        if (ok) { if (id) await load(); else onClose(); }
    };
    const send = async () => { if (await run(() => api.post(`${A}/inventory/purchase-orders/${id}/send`), t('ad.po.sent'))) await load(); };
    const cancel = async () => {
        const c = await confirm({ title: t('ad.po.cancelTitle'), description: t('ad.po.cancelBody'), danger: true, confirmLabel: t('ad.po.cancel') });
        if (c.confirmed && (await run(() => api.post(`${A}/inventory/purchase-orders/${id}/cancel`), t('ad.saved')))) onClose();
    };
    const startReceive = () => setReceiving(Object.fromEntries((po?.lines ?? []).map((l) => [l.id!, { qty: String(Math.max(0, Number(l.qty_ordered) - Number(l.qty_received ?? 0))), batch_no: '', expiry_date: '' }])));
    const receive = async () => {
        const rows = Object.entries(receiving ?? {}).filter(([, v]) => Number(v.qty) > 0).map(([line_id, v]) => ({ line_id, qty: Number(v.qty), batch_no: v.batch_no, expiry_date: v.expiry_date || null }));
        if (await run(() => api.post(`${A}/inventory/purchase-orders/${id}/receive`, { supplier_invoice_no: invoice || null, lines: rows }), t('ad.po.received'))) { setReceiving(null); await load(); }
    };
    const total = lines.reduce((n, l) => n + Number(l.qty_ordered || 0) * Number(l.unit_cost || 0), 0);
    const canReceive = can('purchase_orders.receive') && po && ['sent', 'partially_received'].includes(po.status);
    const title = id ? (po?.po_no ?? '…') : t('ad.new', { what: t('ad.n.po') });
    return (
        <Sheet open wide onClose={onClose} title={title} description={po ? t(`ad.po.st.${po.status}` as MessageKey) : undefined}
            footer={receiving ? <><Button onClick={() => setReceiving(null)}>{t('common.cancel')}</Button><Button variant="primary" loading={busy} onClick={() => void receive()} data-testid="po-receive-save">{t('ad.po.postReceipt')}</Button></> : <>
                {po && draft && can('purchase_orders.approve') ? <Button variant="ghost" className="me-auto text-danger" onClick={() => void cancel()}>{t('ad.po.cancel')}</Button> : null}
                <Button onClick={onClose}>{t('common.close')}</Button>
                {draft && can('purchase_orders.create') ? <Button variant={po ? 'secondary' : 'primary'} loading={busy} onClick={() => void save()} data-testid="po-save">{t('common.save')}</Button> : null}
                {po && draft && can('purchase_orders.approve') ? <Button variant="primary" loading={busy} onClick={() => void send()} data-testid="po-send">{t('ad.po.send')}</Button> : null}
                {canReceive ? <Button variant="primary" onClick={startReceive} data-testid="po-receive">{t('ad.po.receive')}</Button> : null}</>}>
            <div className="flex flex-col gap-4">
                <FormAlert message={formError} />
                {receiving && po ? (
                    <>
                        <p className="text-[13px] text-ink-3">{t('ad.po.receiveHint')}</p>
                        <Input label={t('ad.po.invoiceNo')} value={invoice} onChange={(e) => setInvoice(e.target.value)} />
                        {po.lines.map((l, i) => (
                            <div key={l.id} className="border-t border-line pt-3">
                                <p className="mb-2 text-sm font-medium">{l.item} <span className="font-normal text-ink-3">· {t('ad.po.outstanding', { n: trimNumber(Number(l.qty_ordered) - Number(l.qty_received ?? 0)), uom: l.uom ?? '' })}</span></p>
                                <div className="grid grid-cols-3 gap-2">
                                    <Input label={t('ad.inv.quantity')} type="number" step="any" min="0" value={receiving[l.id!]?.qty ?? ''} error={errors[`lines.${i}.qty`]} onChange={(e) => setReceiving({ ...receiving, [l.id!]: { ...receiving[l.id!]!, qty: e.target.value } })} />
                                    <Input label={t('ad.inv.batchNo')} value={receiving[l.id!]?.batch_no ?? ''} error={errors[`lines.${i}.batch_no`]} onChange={(e) => setReceiving({ ...receiving, [l.id!]: { ...receiving[l.id!]!, batch_no: e.target.value } })} />
                                    <Input label={t('ad.f.expiry')} type="date" value={receiving[l.id!]?.expiry_date ?? ''} error={errors[`lines.${i}.expiry_date`]} onChange={(e) => setReceiving({ ...receiving, [l.id!]: { ...receiving[l.id!]!, expiry_date: e.target.value } })} />
                                </div>
                            </div>
                        ))}
                    </>
                ) : (
                    <>
                        {po && !draft ? (
                            <>
                        <dl className="grid grid-cols-2 gap-3 text-[13px]">
                            <div><dt className="text-ink-3">{t('ad.f.supplier')}</dt><dd className="font-medium text-ink">{po.supplier}</dd></div>
                            <div><dt className="text-ink-3">{t('ad.po.expected')}</dt><dd className="text-ink">{po.expected_at ? formatDate(po.expected_at) : '–'}</dd></div>
                        </dl>
                        <ul className="divide-y divide-line border-y border-line text-[13px]">
                            {po.lines.map((l) => (
                                <li key={l.id} className="flex items-start justify-between gap-3 py-2.5">
                                    <span className="min-w-0"><span className="block font-medium text-ink">{l.item}</span><span className="text-ink-3">{t('ad.po.receivedOf', { got: trimNumber(l.qty_received ?? 0), of: trimNumber(l.qty_ordered) })} {l.uom ?? ''} · {t('ad.po.unitCost')} {money(l.unit_cost || 0)}</span></span>
                                    <span className="shrink-0 tabular-nums">{money(Number(l.qty_ordered) * Number(l.unit_cost || 0))}</span>
                                </li>
                            ))}
                        </ul>
                        <p className="text-end text-sm font-semibold">{t('ad.po.total')}: {money(total)}</p>
                        {po.notes ? <p className="text-[13px] text-ink-2">{po.notes}</p> : null}
                            </>
                        ) : id && !po ? <p className="text-[13px] text-ink-3">{t('common.loading')}</p> : (
                            <>
                        <Select label={t('ad.f.supplier')} required value={supplier} error={errors.supplier_id} onChange={(e) => setSupplier(e.target.value)} options={[{ value: '', label: t('ad.choose') }, ...suppliers.rows.map((s) => ({ value: s.id, label: s.name }))]} />
                        <Input label={t('ad.po.expected')} type="date" value={expected} error={errors.expected_at} onChange={(e) => setExpected(e.target.value)} />
                        <div>
                            <h3 className="mb-2 text-[14px] font-semibold text-ink">{t('ad.po.lines')}</h3>
                            {errors.lines ? <p role="alert" className="mb-2 text-xs text-danger">{errors.lines}</p> : null}
                            <ul className="flex flex-col gap-3">
                                {lines.map((l, i) => (
                                    <li key={i} className="border-t border-line pt-3">
                                        <AsyncSelect label={t('ad.test.item')} value={l.item_id ? { value: l.item_id, label: l.item } : null} loader={adminItemLoader} minChars={1} error={errors[`lines.${i}.item_id`]} onChange={(o) => setLines(lines.map((x, k) => (k === i ? { ...x, item_id: o?.value ?? '', item: o?.label ?? '' } : x)))} />
                                        <div className="mt-2 grid grid-cols-2 gap-2">
                                            <Input label={t('ad.inv.quantity')} type="number" step="any" min="0" value={l.qty_ordered} error={errors[`lines.${i}.qty_ordered`]} onChange={(e) => setLines(lines.map((x, k) => (k === i ? { ...x, qty_ordered: e.target.value } : x)))} />
                                            <MoneyInput label={t('ad.po.unitCost')} value={l.unit_cost} error={errors[`lines.${i}.unit_cost`]} onChange={(v) => setLines(lines.map((x, k) => (k === i ? { ...x, unit_cost: v } : x)))} />
                                        </div>
                                        <div className="mt-1 flex justify-end"><Button size="sm" variant="ghost" className="text-danger" icon={<Trash2 className="size-4" aria-hidden />} onClick={() => setLines(lines.filter((_, k) => k !== i))}>{t('ad.remove')}</Button></div>
                                    </li>
                                ))}
                            </ul>
                            <div className="mt-3"><Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={() => setLines([...lines, { item_id: '', item: '', qty_ordered: '1', unit_cost: '' }])}>{t('ad.po.addLine')}</Button></div>
                            <p className="mt-3 text-end text-sm font-semibold">{t('ad.po.total')}: {money(total)}</p>
                        </div>
                        <Textarea label={t('ad.inv.note')} value={notes} onChange={(e) => setNotes(e.target.value)} />
                            </>
                        )}
                        {po && po.receipts.length ? (
                            <div><h3 className="mb-2 text-[14px] font-semibold text-ink">{t('ad.po.receipts')}</h3><ul className="text-sm text-ink-2">{po.receipts.map((r) => <li key={r.id}><span className="ltr-iso font-medium">{r.grn_no}</span> · {formatDate(r.received_at, true)}{r.supplier_invoice_no ? ` · ${r.supplier_invoice_no}` : ''}</li>)}</ul></div>
                        ) : null}
                    </>
                )}
            </div>
        </Sheet>
    );
}
