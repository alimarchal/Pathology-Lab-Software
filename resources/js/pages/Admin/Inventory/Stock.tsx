import { useEffect, useMemo, useState } from 'react';
import { AlertTriangle, CalendarClock, PackagePlus } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { AsyncSelect, FormAlert, useApiForm } from '@/components/form';
import { Badge, Button, Card, Input, Sheet, Tabs, useToast } from '@/components/ui';
import { InventoryNav } from '@/components/admin/InventoryNav';
import { MasterList } from '@/components/admin/MasterList';
import { A, adminItemLoader, trimNumber, type Envelope } from '@/lib/admin/api';
import { masterSpec } from '@/lib/admin/masters';
import { api } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { formatDate } from '@/lib/format';

interface StockRow { id: string; sku: string; name: string; category: string | null; uom: string; reorder_level: string; on_hand: string; nearest_expiry: string | null; status: 'out' | 'low' | 'expiring' | 'ok'; supplier: string | null }
interface Alerts { low_count: number; expiring_count: number; expired_count: number; warning_days: number; low: Array<{ id: string; name: string; on_hand: string; reorder_level: string; uom: string }>; expiring: Array<{ id: string; name: string; batch_no: string; expiry_date: string; expired: boolean }> }

const TONE = { out: 'danger', low: 'warning', expiring: 'warning', ok: 'success' } as const;

export default function Stock({ tab: initialTab }: { tab?: 'suppliers' }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const [tab, setTab] = useState<'stock' | 'items'>('stock');
    const suppliersView = initialTab === 'suppliers' && can('suppliers.view');
    const [alerts, setAlerts] = useState<Alerts | null>(null);
    const [opening, setOpening] = useState(false);
    useEffect(() => { if (can('stock.view')) void api.get<{ data: Alerts }>(`${A}/inventory/alerts`).then((r) => setAlerts(r.data)).catch(() => undefined); }, [can]);
    const items = useMemo(() => masterSpec('items', t)!, [t]);
    const suppliers = useMemo(() => masterSpec('suppliers', t)!, [t]);
    const tabs = [
        ...(can('stock.view') ? [{ key: 'stock' as const, label: t('ad.inv.stock') }] : []),
        ...(can('items.view') ? [{ key: 'items' as const, label: t('ad.m.items') }] : []),
    ];
    const current = tabs.some((x) => x.key === tab) ? tab : (tabs[0]?.key ?? 'stock');
    return (
        <AppLayout title={suppliersView ? t('nav.i.suppliers') : t('nav.i.inventory')} wide actions={can('stock.adjust') ? <Button variant="primary" icon={<PackagePlus className="size-4" aria-hidden />} onClick={() => setOpening(true)} data-testid="opening-new">{t('ad.inv.opening')}</Button> : undefined}>
            <InventoryNav />
            {alerts && (alerts.low_count > 0 || alerts.expiring_count > 0 || alerts.expired_count > 0) ? (
                <div className="mb-5 grid grid-cols-1 gap-4 lg:grid-cols-2" data-testid="stock-alerts">
                    {alerts.low_count > 0 ? (
                        <Card className="p-4">
                            <h2 className="mb-2 flex items-center gap-2 text-[15px] font-semibold text-ink"><AlertTriangle className="size-4 text-warning" aria-hidden />{t('ad.inv.lowTitle', { n: alerts.low_count })}</h2>
                            <ul className="flex flex-col gap-1 text-sm">{alerts.low.slice(0, 5).map((l) => <li key={l.id} className="flex justify-between gap-3"><span className="truncate">{l.name}</span><span className="tabular-nums text-ink-2">{trimNumber(l.on_hand)} / {trimNumber(l.reorder_level)} {l.uom}</span></li>)}</ul>
                        </Card>
                    ) : null}
                    {alerts.expiring_count + alerts.expired_count > 0 ? (
                        <Card className="p-4">
                            <h2 className="mb-2 flex items-center gap-2 text-[15px] font-semibold text-ink"><CalendarClock className="size-4 text-warning" aria-hidden />{t('ad.inv.expTitle', { n: alerts.expiring_count + alerts.expired_count, days: alerts.warning_days })}</h2>
                            <ul className="flex flex-col gap-1 text-sm">{alerts.expiring.slice(0, 5).map((l) => <li key={l.id} className="flex justify-between gap-3"><span className="truncate">{l.name} <span className="ltr-iso text-ink-3">{l.batch_no}</span></span><span className={l.expired ? 'font-medium text-danger' : 'text-ink-2'}>{formatDate(l.expiry_date)}{l.expired ? ` · ${t('ad.inv.expired')}` : ''}</span></li>)}</ul>
                        </Card>
                    ) : null}
                </div>
            ) : null}
            {!suppliersView && tabs.length > 1 ? <div className="no-print mb-4"><Tabs items={tabs} value={current} onChange={setTab} /></div> : null}
            {suppliersView ? <MasterList spec={suppliers} /> : current === 'stock' ? <StockList /> : <MasterList spec={items} />}
            {opening ? <OpeningSheet onClose={() => setOpening(false)} /> : null}
        </AppLayout>
    );
}

function StockList() {
    const { t } = useI18n();
    const defaults = useMemo(() => ({ sort: 'name' }), []);
    const list = useFetchList<StockRow>(`${A}/inventory/stock`, { defaults, syncUrl: false });
    const filters: FilterDef[] = [
        { key: 'category', type: 'select', label: t('ad.f.category'), options: ['reagent', 'consumable', 'kit', 'calibrator', 'control', 'general'].map((k) => ({ value: k, label: t(`ad.icat.${k}` as MessageKey) })) },
        { key: 'low', type: 'boolean', label: t('ad.inv.onlyLow') },
        { key: 'expiring', type: 'boolean', label: t('ad.inv.onlyExpiring') },
    ];
    const columns: DataListColumn<StockRow>[] = [
        { key: 'sku', header: t('ad.f.sku'), sortKey: 'sku', required: true, card: 'subtitle', cell: (r) => <span className="ltr-iso font-medium">{r.sku}</span>, value: (r) => r.sku },
        { key: 'name', header: t('ad.f.name'), sortKey: 'name', required: true, card: 'title', cell: (r) => r.name, value: (r) => r.name },
        { key: 'on', header: t('ad.inv.onHand'), sortKey: 'on_hand', align: 'end', required: true, cell: (r) => <span className="tabular-nums">{trimNumber(r.on_hand)} {r.uom}</span>, value: (r) => trimNumber(r.on_hand) },
        { key: 're', header: t('ad.f.reorderLevel'), align: 'end', show: 'lg', cell: (r) => <span className="tabular-nums">{trimNumber(r.reorder_level)}</span>, value: (r) => trimNumber(r.reorder_level) },
        { key: 'exp', header: t('ad.inv.nearestExpiry'), sortKey: 'nearest_expiry', show: 'lg', cell: (r) => (r.nearest_expiry ? formatDate(r.nearest_expiry) : ''), value: (r) => r.nearest_expiry ?? '' },
        { key: 'sup', header: t('ad.f.supplier'), show: 'xl', cell: (r) => r.supplier ?? '', value: (r) => r.supplier ?? '' },
        { key: 'st', header: t('ad.status'), card: 'badge', cell: (r) => <Badge tone={TONE[r.status]}>{t(`ad.inv.st.${r.status}` as MessageKey)}</Badge>, value: (r) => r.status },
    ];
    return <DataList<StockRow> id="inv-stock" title={t('ad.inv.stock')} list={list} rows={list.rows} meta={list.meta} error={list.error?.message ?? null} rowKey={(r) => r.id} filters={filters} columns={columns} searchKey="search" emptyTitle={t('ad.inv.empty')} emptyDescription={t('ad.inv.emptyHint')} />;
}

function OpeningSheet({ onClose }: { onClose: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm<Record<string, unknown>>({ item_id: null, batch_no: '', expiry_date: '', quantity: '', unit_cost: '' });
    const [item, setItem] = useState<{ value: string; label: string } | null>(null);
    const save = async () => {
        try {
            await form.submit<Envelope<unknown>>('POST', `${A}/inventory/opening`, { item_id: item?.value, expiry_date: form.data.expiry_date || null, quantity: Number(form.data.quantity), unit_cost: form.data.unit_cost === '' ? 0 : Number(form.data.unit_cost) });
            toast.success(t('ad.inv.openingDone'));
            onClose();
        } catch { /* in form */ }
    };
    return (
        <Sheet open onClose={onClose} title={t('ad.inv.opening')} description={t('ad.inv.openingHint')} footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={form.processing} onClick={() => void save()} data-testid="opening-save">{t('common.save')}</Button></>}>
            <form className="flex flex-col gap-4" noValidate onSubmit={(e) => { e.preventDefault(); void save(); }}>
                <FormAlert message={form.formError} />
                <AsyncSelect label={t('ad.test.item')} value={item} onChange={setItem} loader={adminItemLoader} minChars={1} required error={form.errors.item_id} />
                <Input label={t('ad.inv.batchNo')} required value={String(form.data.batch_no)} error={form.errors.batch_no} onChange={(e) => form.set('batch_no', e.target.value)} />
                <Input label={t('ad.f.expiry')} type="date" value={String(form.data.expiry_date)} error={form.errors.expiry_date} onChange={(e) => form.set('expiry_date', e.target.value)} />
                <Input label={t('ad.inv.quantity')} type="number" step="any" min="0" required value={String(form.data.quantity)} error={form.errors.quantity} onChange={(e) => form.set('quantity', e.target.value)} />
                <Input label={t('ad.f.cost')} type="number" step="any" min="0" value={String(form.data.unit_cost)} error={form.errors.unit_cost} onChange={(e) => form.set('unit_cost', e.target.value)} />
                <button type="submit" className="sr-only" tabIndex={-1}>{t('common.save')}</button>
            </form>
        </Sheet>
    );
}
