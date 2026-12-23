import { useEffect, useMemo, useState } from 'react';
import { usePage } from '@inertiajs/react';
import { AlertTriangle, CalendarClock, CalendarX2, PackagePlus } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { AsyncSelect, FormAlert, useApiForm } from '@/components/form';
import { Badge, Button, Input, Sheet, Stat, useToast } from '@/components/ui';
import { InventoryNav } from '@/components/admin/InventoryNav';
import { MasterList } from '@/components/admin/MasterList';
import { A, adminItemLoader, trimNumber, type Envelope } from '@/lib/admin/api';
import { masterSpec } from '@/lib/admin/masters';
import { api } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { formatDate } from '@/lib/format';

interface StockRow { id: string; sku: string; name: string; category: string | null; uom: string; reorder_level: string; on_hand: string; nearest_expiry: string | null; status: 'out' | 'low' | 'expiring' | 'ok'; supplier: string | null }
interface Alerts { low_count: number; expiring_count: number; expired_count: number; warning_days: number }

const TONE = { out: 'danger', low: 'warning', expiring: 'warning', ok: 'success' } as const;

/** Stock on hand, the item list (`?view=items`) and suppliers (own address): one screen, one list at a time. */
export default function Stock({ tab }: { tab?: 'suppliers' }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const { url } = usePage();
    const wantItems = new URLSearchParams(url.split('?')[1] ?? '').get('view') === 'items';
    const slug = tab === 'suppliers' && can('suppliers.view') ? 'suppliers' : can('items.view') && (wantItems || !can('stock.view')) ? 'items' : null;
    const spec = useMemo(() => (slug ? masterSpec(slug, t) : null), [slug, t]);
    if (!spec) return <StockPage />;
    return (
        <MasterList
            key={spec.slug}
            spec={spec}
            page={({ action, list }) => (
                <AppLayout title={slug === 'suppliers' ? t('nav.i.suppliers') : t('ad.m.items')} actions={action}>
                    <InventoryNav />
                    {list}
                </AppLayout>
            )}
        />
    );
}

function StockPage() {
    const { t } = useI18n();
    const { can } = usePermission();
    const [alerts, setAlerts] = useState<Alerts | null>(null);
    const [opening, setOpening] = useState(false);
    const [tick, setTick] = useState(0);
    useEffect(() => { if (can('stock.view')) void api.get<{ data: Alerts }>(`${A}/inventory/alerts`).then((r) => setAlerts(r.data)).catch(() => undefined); }, [can, tick]);
    const icon = 'size-4';
    return (
        <AppLayout title={t('nav.i.inventory')} actions={can('stock.adjust') ? <Button variant="primary" icon={<PackagePlus className={icon} aria-hidden />} onClick={() => setOpening(true)} data-testid="opening-new">{t('ad.inv.opening')}</Button> : undefined}>
            <InventoryNav />
            {alerts && alerts.low_count + alerts.expiring_count + alerts.expired_count > 0 ? (
                <div className="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3" data-testid="stock-alerts">
                    <Stat label={t('mc.inv.low')} value={alerts.low_count} href="/inventory?filter[state]=low" tone="warning" icon={<AlertTriangle className={icon} aria-hidden />} />
                    <Stat label={t('mc.inv.expiring', { n: alerts.warning_days })} value={alerts.expiring_count} href="/inventory/batches?filter[state]=expiring" tone="warning" icon={<CalendarClock className={icon} aria-hidden />} />
                    <Stat label={t('mc.inv.expired')} value={alerts.expired_count} href="/inventory/batches?filter[state]=expired" tone="danger" icon={<CalendarX2 className={icon} aria-hidden />} />
                </div>
            ) : null}
            <StockList key={tick} />
            {opening ? <OpeningSheet onClose={() => setOpening(false)} onSaved={() => { setOpening(false); setTick((n) => n + 1); }} /> : null}
        </AppLayout>
    );
}

function StockList() {
    const { t } = useI18n();
    const defaults = useMemo(() => ({ sort: 'name' }), []);
    const list = useFetchList<StockRow>(`${A}/inventory/stock`, { defaults });
    const filters: FilterDef[] = [
        { key: 'state', type: 'select', label: t('ad.status'), options: [{ value: 'low', label: t('mc.inv.low') }, { value: 'expiring', label: t('ad.inv.st.expiring') }] },
        { key: 'category', type: 'select', label: t('ad.f.category'), options: ['reagent', 'consumable', 'kit', 'calibrator', 'control', 'general'].map((k) => ({ value: k, label: t(`ad.icat.${k}` as MessageKey) })) },
        { key: 'low', type: 'boolean', label: t('ad.inv.onlyLow') }, // the dashboard tile links here with filter[low]=1
    ];
    const columns: DataListColumn<StockRow>[] = [
        { key: 'name', header: t('ad.f.name'), sortKey: 'name', required: true, card: 'title', cell: (r) => <span className="font-medium">{r.name}</span>, value: (r) => r.name },
        { key: 'sku', header: t('ad.f.sku'), sortKey: 'sku', required: true, card: 'subtitle', cell: (r) => <span className="ltr-iso">{r.sku}</span>, value: (r) => r.sku },
        { key: 'on', header: t('ad.inv.onHand'), sortKey: 'on_hand', align: 'end', required: true, cell: (r) => <span className="tabular-nums">{trimNumber(r.on_hand)} {r.uom}</span>, value: (r) => trimNumber(r.on_hand) },
        { key: 're', header: t('ad.f.reorderLevel'), align: 'end', show: 'lg', cell: (r) => <span className="tabular-nums">{trimNumber(r.reorder_level)}</span>, value: (r) => trimNumber(r.reorder_level) },
        { key: 'exp', header: t('ad.inv.nearestExpiry'), sortKey: 'nearest_expiry', show: 'lg', cell: (r) => (r.nearest_expiry ? formatDate(r.nearest_expiry) : ''), value: (r) => r.nearest_expiry ?? '' },
        { key: 'sup', header: t('ad.f.supplier'), show: 'xl', cell: (r) => r.supplier ?? '', value: (r) => r.supplier ?? '' },
        { key: 'st', header: t('ad.status'), card: 'badge', cell: (r) => <Badge tone={TONE[r.status]}>{t(`ad.inv.st.${r.status}` as MessageKey)}</Badge>, value: (r) => r.status },
    ];
    return <DataList<StockRow> id="inv-stock" title={t('ad.inv.stock')} list={list} rows={list.rows} meta={list.meta} error={list.error?.message ?? null} rowKey={(r) => r.id} filters={filters} quickKey="state" columns={columns} searchKey="search" emptyTitle={t('ad.inv.empty')} emptyDescription={t('ad.inv.emptyHint')} />;
}

function OpeningSheet({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm<Record<string, unknown>>({ item_id: null, batch_no: '', expiry_date: '', quantity: '', unit_cost: '' });
    const [item, setItem] = useState<{ value: string; label: string } | null>(null);
    const save = async () => {
        try {
            await form.submit<Envelope<unknown>>('POST', `${A}/inventory/opening`, { item_id: item?.value, expiry_date: form.data.expiry_date || null, quantity: Number(form.data.quantity), unit_cost: form.data.unit_cost === '' ? 0 : Number(form.data.unit_cost) });
            toast.success(t('ad.inv.openingDone'));
            onSaved();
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
