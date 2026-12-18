import { Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { endpointLoader, referrerLoader, testLoader } from '@/components/form';
import { StatusBadge } from '@/components/counter/CounterBits';
import { Badge } from '@/components/ui';
import { Can } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { priorityLabel, statusLabel, useMoney } from '@/lib/counter';
import type { Paginated } from '@/types/shared';
import type { OrderRow } from '@/types/counter';

const ONLY = ['orders', 'filters'];
const DEFAULTS = { sort: '-ordered_at' };
const centreLoader = endpointLoader<{ id: string; name: string; code?: string }>('/lab/collection-centres/search', (r) => ({ value: r.id, label: r.name, description: r.code }));
const corporateLoader = endpointLoader<{ id: string; name: string; code?: string }>('/lab/corporate-clients/search', (r) => ({ value: r.id, label: r.name, description: r.code }));

export default function OrdersIndex({ orders }: { orders: Paginated<OrderRow> }) {
    const { t } = useI18n();
    const money = useMoney();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const statuses = ['registered', 'sample_collected', 'in_progress', 'completed', 'cancelled'].map((s) => ({ value: s, label: statusLabel(s) }));
    const filters: FilterDef[] = [
        { key: 'patient_name', type: 'text', label: t('cn.order.patient') },
        { key: 'order_no', type: 'text', label: t('cn.order.no') },
        { key: 'mrn', type: 'text', label: 'MRN' },
        { key: 'ordered', type: 'dateRange', label: t('cn.order.date'), fromKey: 'from', toKey: 'to' },
        { key: 'status', type: 'multiselect', label: t('cn.col.status'), options: statuses },
        { key: 'priority', type: 'select', label: t('cn.order.priority'), options: (['routine', 'urgent', 'stat'] as const).map((p) => ({ value: p, label: priorityLabel(p) })) },
        { key: 'source', type: 'select', label: t('cn.order.source'), options: ['walk_in', 'home_collection', 'centre', 'corporate'].map((s) => ({ value: s, label: t(`cn.source.${s}` as 'cn.source.walk_in') })) },
        { key: 'referrer_id', type: 'async', label: t('cn.order.referrer'), loader: referrerLoader },
        { key: 'collection_centre_id', type: 'async', label: t('cn.order.centre'), loader: centreLoader },
        { key: 'corporate_client_id', type: 'async', label: t('cn.order.corporate'), loader: corporateLoader },
        { key: 'test_id', type: 'async', label: t('cn.order.test'), loader: testLoader },
        { key: 'unpaid', type: 'boolean', label: t('cn.order.unpaid') },
        { key: 'open', type: 'boolean', label: t('cn.order.openOnly') },
    ];
    const columns: DataListColumn<OrderRow>[] = [
        { key: 'order_no', header: t('cn.order.no'), sortKey: 'order_no', required: true, card: 'title', cell: (o) => <span className="ltr-iso font-medium whitespace-nowrap tabular-nums">{o.order_no}</span>, value: (o) => o.order_no },
        { key: 'patient', header: t('cn.order.patient'), sortKey: 'patient_name', required: true, card: 'subtitle', cell: (o) => <span><span className="block">{o.patient_name}</span><span className="ltr-iso block text-[13px] text-ink-2">{o.patient_mrn}</span></span>, value: (o) => `${o.patient_name} (${o.patient_mrn})` },
        { key: 'status', header: t('cn.col.status'), sortKey: 'status', card: 'badge', cell: (o) => <StatusBadge group="order" status={o.status} />, value: (o) => statusLabel(o.status) },
        { key: 'priority', header: t('cn.order.priority'), sortKey: 'priority', show: 'xl', cell: (o) => (o.priority === 'routine' ? priorityLabel(o.priority) : <Badge tone={o.priority === 'stat' ? 'danger' : 'warning'}>{priorityLabel(o.priority)}</Badge>), value: (o) => priorityLabel(o.priority) },
        { key: 'ordered', header: t('cn.order.date'), sortKey: 'ordered_at', show: 'xl', cell: (o) => <span className="whitespace-nowrap">{formatDate(o.ordered_at, true)}</span>, value: (o) => formatDate(o.ordered_at, true) },
        { key: 'total', header: t('cn.order.total'), align: 'end', cell: (o) => (o.invoice_total ? money(o.invoice_total) : ''), value: (o) => o.invoice_total ?? '' },
        { key: 'balance', header: t('cn.invoice.balance'), align: 'end', cell: (o) => (o.invoice_balance && Number(o.invoice_balance) > 0 ? <span className="font-medium text-danger">{money(o.invoice_balance)}</span> : o.invoice_balance ? money(o.invoice_balance) : ''), value: (o) => o.invoice_balance ?? '' },
        { key: 'source', header: t('cn.order.source'), show: 'xl', defaultHidden: true, cell: (o) => t(`cn.source.${o.source}` as 'cn.source.walk_in'), value: (o) => o.source },
    ];
    return (
        <AppLayout
            title={t('nav.i.orders')}
            wide
            actions={
                <Can perm="orders.create">
                    <Link href="/orders/create" className="inline-flex h-9 items-center gap-2 rounded-[10px] bg-accent-solid px-4 text-sm font-medium text-white shadow-sm hover:brightness-110">
                        <Plus className="size-4" aria-hidden />
                        <span className="max-sm:sr-only">{t('cn.order.new')}</span>
                    </Link>
                </Can>
            }
        >
            <DataList<OrderRow>
                id="orders"
                title={t('nav.i.orders')}
                list={list}
                rows={orders.data}
                meta={orders}
                rowKey={(o) => o.id}
                rowHref={(o) => `/orders/${o.id}`}
                searchKey="patient_name"
                searchPlaceholder={t('cn.order.searchPh')}
                filters={filters}
                columns={columns}
                emptyTitle={t('cn.order.empty')}
                emptyDescription={t('cn.order.emptyDesc')}
            />
        </AppLayout>
    );
}
