import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Banknote, FileText, ListChecks } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { endpointLoader } from '@/components/form';
import { StatusBadge } from '@/components/counter/CounterBits';
import { PaySheet } from '@/components/counter/PaySheet';
import { MoneyTabs } from '@/components/finance/bits';
import { PrintPreviewSheet } from '@/components/print/PrintPreviewSheet';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { statusLabel, useMoney } from '@/lib/counter';
import { usePermission } from '@/lib/permissions';
import type { Paginated } from '@/types/shared';
import type { InvoiceRow } from '@/types/counter';

const ONLY = ['invoices', 'filters'];
const DEFAULTS = { sort: '-created_at' };
const corporateLoader = endpointLoader<{ id: string; name: string; code?: string }>('/lab/corporate-clients/search', (r) => ({ value: r.id, label: r.name, description: r.code }));

export default function Invoices({ invoices }: { invoices: Paginated<InvoiceRow> }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const money = useMoney();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const [printing, setPrinting] = useState<InvoiceRow | null>(null);
    const [paying, setPaying] = useState<InvoiceRow | null>(null);
    const filters: FilterDef[] = [
        { key: 'patient_name', type: 'text', label: t('cn.order.patient') },
        { key: 'invoice_no', type: 'text', label: t('cn.invoice.no') },
        { key: 'created', type: 'dateRange', label: t('cn.order.date'), fromKey: 'from', toKey: 'to' },
        { key: 'status', type: 'select', label: t('cn.col.status'), options: ['issued', 'partially_paid', 'paid', 'void'].map((s) => ({ value: s, label: statusLabel(s) })) },
        { key: 'due_before', type: 'text', label: t('cn.invoice.dueBefore'), placeholder: 'YYYY-MM-DD' },
        { key: 'corporate_client_id', type: 'async', label: t('cn.order.corporate'), loader: corporateLoader },
        { key: 'outstanding', type: 'boolean', label: t('cn.invoice.outstanding') },
        { key: 'overdue', type: 'boolean', label: t('cn.invoice.overdue') },
    ];
    const columns: DataListColumn<InvoiceRow>[] = [
        { key: 'no', header: t('cn.invoice.no'), sortKey: 'invoice_no', required: true, card: 'title', cell: (i) => <span className="ltr-iso font-medium whitespace-nowrap tabular-nums">{i.invoice_no}</span>, value: (i) => i.invoice_no },
        { key: 'patient', header: t('cn.order.patient'), required: true, card: 'subtitle', cell: (i) => <span>{i.patient_name} <span className="ltr-iso text-ink-3">{i.patient_mrn}</span></span>, value: (i) => i.patient_name },
        { key: 'status', header: t('cn.col.status'), sortKey: 'status', card: 'badge', cell: (i) => <StatusBadge group="invoice" status={i.status} />, value: (i) => statusLabel(i.status) },
        { key: 'date', header: t('cn.order.date'), sortKey: 'created_at', cell: (i) => formatDate(i.created_at), value: (i) => formatDate(i.created_at) },
        { key: 'due', header: t('cn.invoice.due'), sortKey: 'due_date', show: 'xl', cell: (i) => (i.due_date ? formatDate(i.due_date) : ''), value: (i) => (i.due_date ? formatDate(i.due_date) : '') },
        { key: 'total', header: t('cn.order.total'), sortKey: 'total', align: 'end', cell: (i) => money(i.total), value: (i) => i.total },
        { key: 'paid', header: t('cn.invoice.paid'), align: 'end', show: 'xl', cell: (i) => money(i.amount_paid), value: (i) => i.amount_paid },
        { key: 'balance', header: t('cn.invoice.balance'), sortKey: 'balance', align: 'end', cell: (i) => (Number(i.balance) > 0 ? <span className="font-medium text-danger">{money(i.balance)}</span> : money(i.balance)), value: (i) => i.balance },
    ];
    return (
        <AppLayout title={t('nav.i.billing')}>
            <MoneyTabs area="billing" />
            <DataList<InvoiceRow>
                id="invoices"
                title={t('cn.tab.invoices')}
                list={list}
                rows={invoices.data}
                meta={invoices}
                rowKey={(i) => i.id}
                rowHref={(i) => `/billing/invoices/${i.id}`}
                rowActions={(i) => [
                    { key: 'pay', label: t('cn.pay.take'), icon: <Banknote className="size-4 text-ink-3" aria-hidden />, onClick: () => setPaying(i), hidden: !can('payments.create') || i.status === 'void' || Number(i.balance) <= 0 },
                    { key: 'print', label: t('cn.print.invoice'), icon: <FileText className="size-4 text-ink-3" aria-hidden />, onClick: () => setPrinting(i), hidden: !can('invoices.print') },
                    { key: 'order', label: t('cn.invoice.order'), icon: <ListChecks className="size-4 text-ink-3" aria-hidden />, href: `/orders/${i.order_id}`, hidden: !can('orders.view') },
                ]}
                searchKey="patient_name"
                searchPlaceholder={t('cn.order.searchPh')}
                quickKey="status"
                filters={filters}
                columns={columns}
                emptyTitle={t('cn.invoice.empty')}
            />
            {printing ? <PrintPreviewSheet open onClose={() => setPrinting(null)} url={`/print/invoices/${printing.id}`} kind="invoice" /> : null}
            {paying ? <PaySheet open onClose={() => setPaying(null)} invoice={{ id: paying.id, invoice_no: paying.invoice_no, balance: paying.balance }} onPaid={() => router.reload()} /> : null}
        </AppLayout>
    );
}
