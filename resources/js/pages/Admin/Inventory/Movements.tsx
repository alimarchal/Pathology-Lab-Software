import AppLayout from '@/layouts/AppLayout';
import { useMemo } from 'react';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Badge } from '@/components/ui';
import { InventoryNav } from '@/components/admin/InventoryNav';
import { A, trimNumber } from '@/lib/admin/api';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { formatDate } from '@/lib/format';

interface Mv { id: string; moved_at: string; type: string; quantity: string; note: string | null; item: string; sku: string; uom: string; batch_no: string; user: string | null }
const TYPES = ['receipt', 'issue', 'consumption', 'adjustment', 'wastage', 'supplier_return', 'opening'];

/** Append-only ledger: every change of stock leaves one row here. The date range is always bounded (default last 90 days). */
export default function Movements() {
    const { t } = useI18n();
    const defaults = useMemo(() => ({ sort: '-moved_at' }), []);
    const list = useFetchList<Mv>(`${A}/inventory/movements`, { defaults, syncUrl: false });
    const filters: FilterDef[] = [
        { key: 'range', type: 'dateRange', label: t('ad.inv.period'), fromKey: 'from', toKey: 'to' },
        { key: 'type', type: 'select', label: t('ad.inv.mvType'), options: TYPES.map((x) => ({ value: x, label: t(`ad.inv.mv.${x}` as MessageKey) })) },
    ];
    const columns: DataListColumn<Mv>[] = [
        { key: 'at', header: t('ad.inv.when'), sortKey: 'moved_at', required: true, card: 'subtitle', cell: (r) => formatDate(r.moved_at, true), value: (r) => formatDate(r.moved_at, true) },
        { key: 'item', header: t('ad.test.item'), required: true, card: 'title', cell: (r) => r.item, value: (r) => r.item },
        { key: 'batch', header: t('ad.inv.batchNo'), show: 'lg', cell: (r) => <span className="ltr-iso">{r.batch_no}</span>, value: (r) => r.batch_no },
        { key: 'type', header: t('ad.inv.mvType'), card: 'badge', cell: (r) => <Badge tone={Number(r.quantity) < 0 ? 'warning' : 'success'}>{t(`ad.inv.mv.${r.type}` as MessageKey)}</Badge>, value: (r) => r.type },
        { key: 'qty', header: t('ad.inv.quantity'), align: 'end', cell: (r) => <span className="tabular-nums">{Number(r.quantity) > 0 ? '+' : ''}{trimNumber(r.quantity)} {r.uom}</span>, value: (r) => trimNumber(r.quantity) },
        { key: 'user', header: t('ad.inv.by'), show: 'lg', cell: (r) => r.user ?? '', value: (r) => r.user ?? '' },
        { key: 'note', header: t('ad.inv.note'), show: 'xl', cell: (r) => r.note ?? '', value: (r) => r.note ?? '' },
    ];
    return (
        <AppLayout title={t('ad.inv.movements')}>
            <InventoryNav />
            <DataList<Mv> id="inv-movements" title={t('ad.inv.movements')} list={list} rows={list.rows} meta={list.meta} error={list.error?.message ?? null} rowKey={(r) => r.id} filters={filters} quickKey="type" columns={columns} emptyTitle={t('ad.inv.noMovements')} />
        </AppLayout>
    );
}
