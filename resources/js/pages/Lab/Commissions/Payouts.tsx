import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { referrerLoader } from '@/components/form';
import { MoneyTabs } from '@/components/finance/bits';
import { Badge } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { methodLabel, statusLabel, useMoney } from '@/lib/counter';
import { PAYMENT_METHODS, type PayoutRow } from '@/types/counter';
import type { Paginated } from '@/types/shared';

const ONLY = ['payouts', 'filters'];
const DEFAULTS = { sort: '-created_at' };

export default function Payouts({ payouts }: { payouts: Paginated<PayoutRow> }) {
    const { t } = useI18n();
    const money = useMoney();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const filters: FilterDef[] = [
        { key: 'payout_no', type: 'text', label: t('cn.comm.payoutNo') },
        { key: 'referrer_id', type: 'async', label: t('cn.order.referrer'), loader: referrerLoader },
        { key: 'paid', type: 'dateRange', label: t('cn.comm.paidOn'), fromKey: 'from', toKey: 'to' },
        { key: 'method', type: 'select', label: t('cn.pay.method'), options: PAYMENT_METHODS.map((m) => ({ value: m, label: methodLabel(m) })) },
        { key: 'status', type: 'select', label: t('cn.col.status'), options: ['draft', 'paid'].map((s) => ({ value: s, label: statusLabel(s) })) },
    ];
    const columns: DataListColumn<PayoutRow>[] = [
        { key: 'no', header: t('cn.comm.payoutNo'), sortKey: 'payout_no', required: true, card: 'title', cell: (p) => <span className="ltr-iso font-medium">{p.payout_no}</span>, value: (p) => p.payout_no },
        { key: 'referrer', header: t('cn.order.referrer'), card: 'subtitle', cell: (p) => p.referrer_name ?? '', value: (p) => p.referrer_name ?? '' },
        { key: 'period', header: t('cn.comm.period'), show: 'xl', cell: (p) => `${formatDate(p.period_from)} – ${formatDate(p.period_to)}`, value: (p) => `${formatDate(p.period_from)} - ${formatDate(p.period_to)}` },
        { key: 'amount', header: t('cn.pay.amount'), sortKey: 'total_amount', align: 'end', cell: (p) => money(p.total_amount), value: (p) => p.total_amount },
        { key: 'method', header: t('cn.pay.method'), show: 'xl', cell: (p) => methodLabel(p.method), value: (p) => methodLabel(p.method) },
        { key: 'paid', header: t('cn.comm.paidOn'), sortKey: 'paid_at', cell: (p) => (p.paid_at ? <span className="whitespace-nowrap">{formatDate(p.paid_at, true)}</span> : ''), value: (p) => (p.paid_at ? formatDate(p.paid_at, true) : '') },
        { key: 'status', header: t('cn.col.status'), card: 'badge', cell: (p) => <Badge tone={p.status === 'paid' ? 'success' : 'neutral'}>{statusLabel(p.status)}</Badge>, value: (p) => statusLabel(p.status) },
    ];
    return (
        <AppLayout title={t('cn.tab.payouts')}>
            <MoneyTabs area="commissions" />
            <DataList<PayoutRow> id="payouts" title={t('cn.tab.payouts')} list={list} rows={payouts.data} meta={payouts} rowKey={(p) => p.id} quickKey="status" filters={filters} columns={columns} emptyTitle={t('cn.comm.noPayouts')} />
        </AppLayout>
    );
}
