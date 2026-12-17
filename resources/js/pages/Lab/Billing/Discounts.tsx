import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { BillingTabs } from '@/components/counter/CounterBits';
import { Badge, Card } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { useMoney } from '@/lib/counter';
import type { Paginated } from '@/types/shared';
import type { DiscountRow } from '@/types/counter';

const ONLY = ['discounts', 'filters', 'totals'];
const DEFAULTS = { sort: '-created_at' };

export default function Discounts({ discounts, totals }: { discounts: Paginated<DiscountRow>; totals: { count: number; amount: string } }) {
    const { t } = useI18n();
    const money = useMoney();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const filters: FilterDef[] = [
        { key: 'patient_name', type: 'text', label: t('cn.order.patient') },
        { key: 'invoice_no', type: 'text', label: t('cn.invoice.no') },
        { key: 'reason', type: 'text', label: t('cn.disc.reason') },
        { key: 'created', type: 'dateRange', label: t('cn.order.date'), fromKey: 'from', toKey: 'to' },
        { key: 'source', type: 'select', label: t('cn.disc.source'), options: ['manual', 'coupon', 'waiver'].map((s) => ({ value: s, label: t(`cn.disc.src.${s}` as 'cn.disc.src.manual') })) },
        { key: 'mode', type: 'select', label: t('cn.disc.mode'), options: [{ value: 'percent', label: '%' }, { value: 'amount', label: t('cn.disc.amount') }] },
        { key: 'amount', type: 'numberRange', label: t('cn.pay.amount'), minKey: 'min_amount', maxKey: 'max_amount' },
        { key: 'needs_approval', type: 'boolean', label: t('cn.disc.unapproved') },
    ];
    const columns: DataListColumn<DiscountRow>[] = [
        { key: 'date', header: t('cn.order.date'), sortKey: 'created_at', cell: (d) => <span className="whitespace-nowrap">{formatDate(d.created_at, true)}</span>, value: (d) => formatDate(d.created_at, true) },
        { key: 'invoice', header: t('cn.invoice.no'), required: true, card: 'title', cell: (d) => <span className="ltr-iso">{d.invoice_no}</span>, value: (d) => d.invoice_no },
        { key: 'patient', header: t('cn.order.patient'), card: 'subtitle', cell: (d) => d.patient_name ?? '', value: (d) => d.patient_name ?? '' },
        { key: 'source', header: t('cn.disc.source'), sortKey: 'source', card: 'badge', cell: (d) => <Badge tone={d.source === 'coupon' ? 'accent' : 'neutral'}>{t(`cn.disc.src.${d.source}` as 'cn.disc.src.manual')}{d.coupon_code ? ` ${d.coupon_code}` : ''}</Badge>, value: (d) => d.source },
        { key: 'amount', header: t('cn.pay.amount'), sortKey: 'amount', align: 'end', cell: (d) => money(d.amount), value: (d) => d.amount },
        { key: 'reason', header: t('cn.disc.reason'), show: 'xl', cell: (d) => d.reason, value: (d) => d.reason },
        { key: 'by', header: t('cn.disc.by'), show: 'xl', cell: (d) => d.requested_by_name ?? '', value: (d) => d.requested_by_name ?? '' },
        { key: 'approved', header: t('cn.disc.approvedBy'), show: 'xl', cell: (d) => d.approved_by_name ?? '', value: (d) => d.approved_by_name ?? '' },
    ];
    return (
        <AppLayout title={t('cn.tab.discounts')} wide>
            <BillingTabs />
            <Card className="mb-4 flex flex-wrap items-center gap-x-8 gap-y-2 p-4">
                <div><p className="text-xs text-ink-3">{t('cn.disc.totalGiven')}</p><p className="text-xl font-semibold tabular-nums" data-testid="discount-total">{money(totals.amount)}</p></div>
                <div><p className="text-xs text-ink-3">{t('cn.disc.count')}</p><p className="text-xl font-semibold tabular-nums">{totals.count}</p></div>
            </Card>
            <DataList<DiscountRow> id="discounts" title={t('cn.tab.discounts')} list={list} rows={discounts.data} meta={discounts} rowKey={(d) => d.id} rowHref={(d) => `/billing/invoices/${d.invoice_id}`} searchKey="patient_name" filters={filters} columns={columns} emptyTitle={t('cn.disc.empty')} />
        </AppLayout>
    );
}
