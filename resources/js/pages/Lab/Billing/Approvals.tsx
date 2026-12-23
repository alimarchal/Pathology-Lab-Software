import { router } from '@inertiajs/react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { ApprovalActions } from '@/components/counter/ApprovalActions';
import { StatusBadge } from '@/components/counter/CounterBits';
import { MoneyTabs } from '@/components/finance/bits';
import { Badge } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { statusLabel, useMoney } from '@/lib/counter';
import type { Paginated } from '@/types/shared';
import type { ApprovalRow } from '@/types/counter';

const ONLY = ['approvals', 'filters'];
const DEFAULTS = { sort: '-created_at' };

export default function Approvals({ approvals }: { approvals: Paginated<ApprovalRow> }) {
    const { t } = useI18n();
    const money = useMoney();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const filters: FilterDef[] = [
        { key: 'kind', type: 'select', label: t('cn.appr.kind'), options: ['discount', 'waiver', 'refund'].map((k) => ({ value: k, label: t(`cn.kind.${k}` as 'cn.kind.refund') })) },
        { key: 'status', type: 'select', label: t('cn.col.status'), options: ['pending', 'approved', 'rejected', 'cancelled'].map((s) => ({ value: s, label: statusLabel(s) })) },
        { key: 'to_decide', type: 'boolean', label: t('cn.appr.toDecide') },
        { key: 'mine', type: 'boolean', label: t('cn.appr.mine') },
        { key: 'from', type: 'text', label: t('cn.appr.since'), placeholder: 'YYYY-MM-DD' },
    ];
    const amount = (a: ApprovalRow) => (a.payload.amount ? money(String(a.payload.amount)) : a.payload.value ? `${a.payload.value}${a.payload.mode === 'percent' ? '%' : ''}` : '');
    const columns: DataListColumn<ApprovalRow>[] = [
        { key: 'kind', header: t('cn.appr.kind'), required: true, sortKey: 'kind', card: 'title', cell: (a) => <Badge tone="accent">{t(`cn.kind.${a.kind}` as 'cn.kind.refund')}</Badge>, value: (a) => t(`cn.kind.${a.kind}` as 'cn.kind.refund') },
        { key: 'amount', header: t('cn.pay.amount'), align: 'end', cell: amount, value: amount },
        { key: 'reason', header: t('cn.refund.reason'), card: 'subtitle', cell: (a) => a.reason, value: (a) => a.reason },
        { key: 'status', header: t('cn.col.status'), sortKey: 'status', card: 'badge', cell: (a) => <StatusBadge group="approval" status={a.status} />, value: (a) => statusLabel(a.status) },
        { key: 'created', header: t('cn.order.date'), sortKey: 'created_at', show: 'xl', cell: (a) => <span className="whitespace-nowrap">{formatDate(a.created_at, true)}</span>, value: (a) => formatDate(a.created_at, true) },
        { key: 'actions', header: t('cn.col.actions'), required: true, cell: (a) => <ApprovalActions approval={a} onDone={() => router.reload()} />, value: () => '' },
    ];
    return (
        <AppLayout title={t('cn.tab.approvals')}>
            <MoneyTabs area="billing" />
            <DataList<ApprovalRow> id="approvals" title={t('cn.tab.approvals')} list={list} rows={approvals.data} meta={approvals} rowKey={(a) => a.id} quickKey="status" filters={filters} columns={columns} emptyTitle={t('cn.appr.empty')} />
        </AppLayout>
    );
}
