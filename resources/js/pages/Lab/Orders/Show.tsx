import { useEffect, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { Ban, Banknote, Check, Download, FileText, Mail, MessageCircle, Pencil, Plus, X } from 'lucide-react';
import { ReportPrintMenu } from '@/components/print/ReportPrintMenu';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, EmptyState, IconButton, Select, Sheet, Textarea, useToast } from '@/components/ui';
import { RowActions } from '@/components/datalist/RowActions';
import type { RowAction } from '@/components/datalist/types';
import { AiPanel } from '@/components/ai/AiPanel';
import { IssueReport } from '@/components/lab/IssueReport';
import { AsyncSelect, endpointLoader, FormAlert, useApiForm, useConfirm, type AsyncOption } from '@/components/form';
import { KeyValue, PrintDocs, SectionTitle, StatusBadge } from '@/components/counter/CounterBits';
import { TestPicker } from '@/components/counter/TestPicker';
import { PaySheet } from '@/components/counter/PaySheet';
import { PrintButton, PrintHeader } from '@/components/print';
import type { ReportRow } from '@/lib/lab/types';
import { api, HttpError } from '@/lib/http';
import { Can, useFeature, usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { ageLabel, methodLabel, priorityLabel, reasonText, statusLabel, useMoney } from '@/lib/counter';
import { cn } from '@/lib/cn';
import type { SharedProps } from '@/types/shared';
import type { CatalogItem, OrderItemRow, PaymentRow, SampleRow } from '@/types/counter';

interface OrderDetail {
    id: string;
    order_no: string;
    patient_id: string;
    status: string;
    priority: string;
    source: string;
    ordered_at: string;
    clinical_notes: string | null;
    cancel_reason: string | null;
    cancelled_at: string | null;
    patient: { id: string; mrn: string; name: string; sex: string; dob?: string | null } | null;
    referrer: { id: string; name: string } | null;
    corporate: { id: string; name: string } | null;
    centre: { id: string; name: string } | null;
    home_visit: { address: string; scheduled_date: string } | null;
}
interface InvoiceDetail {
    id: string;
    invoice_no: string;
    status: string;
    subtotal: string;
    discount_total: string;
    total: string;
    amount_paid: string;
    balance: string;
    due_date: string | null;
    payments: PaymentRow[];
    discounts: Array<{ id: string; amount: string; mode: string; reason: string; source: string }>;
}

const STEPS = ['registered', 'sample_collected', 'in_progress', 'completed'] as const;
const referrerLoader = endpointLoader<{ id: string; name: string; code?: string }>('/lab/referrers/search', (r) => ({ value: r.id, label: r.name, description: r.code }));
const centreLoader = endpointLoader<{ id: string; name: string; code?: string }>('/lab/collection-centres/search', (r) => ({ value: r.id, label: r.name, description: r.code }));

export default function OrderShow({ order, items, samples, invoice }: { order: OrderDetail; items: OrderItemRow[]; samples: SampleRow[]; invoice: InvoiceDetail | null }) {
    const { t } = useI18n();
    const money = useMoney();
    const toast = useToast();
    const confirm = useConfirm();
    const { can } = usePermission();
    const waOn = useFeature('whatsapp');
    const [payOpen, setPayOpen] = useState(false);
    const [editOpen, setEditOpen] = useState(false);
    const [addOpen, setAddOpen] = useState(false);
    const [reports, setReports] = useState<ReportRow[]>([]);
    const userId = usePage<SharedProps>().props.auth?.user.id ?? '';
    const cancelled = order.status === 'cancelled';
    const stepIdx = STEPS.indexOf(order.status as (typeof STEPS)[number]);
    const lines = items.filter((i) => i.parent_item_id === null);
    const done = items.filter((i) => ['approved', 'completed', 'released'].includes(i.status)).length;
    const balance = invoice ? Number(invoice.balance) : 0;

    useEffect(() => {
        if (!can('reports.view')) return;
        api.get<{ data: ReportRow[] }>('/reports/list', { 'filter[order_id]': order.id, per_page: 100 }).then((r) => setReports(r.data.filter((x) => x.status !== 'superseded').sort((a, b) => a.report_no.localeCompare(b.report_no, undefined, { numeric: true })))).catch(() => undefined);
    }, [order.id, can]);

    // a released report can be downloaded or sent from here; the send sheet itself lives on the report page
    const sendActions = (r: ReportRow): RowAction[] => {
        const sendable = r.status === 'final' && !r.held && can('reports.deliver');
        return [
            { key: 'download', label: t('ui.rep.download'), icon: <Download className="size-4 text-ink-3" aria-hidden />, onClick: () => window.location.assign(`/reports/${r.id}/download`), hidden: !can('reports.print') },
            { key: 'whatsapp', label: t('ui.rep.whatsapp'), icon: <MessageCircle className="size-4 text-ink-3" aria-hidden />, href: `/reports/view/${r.id}?send=whatsapp`, hidden: !sendable || !waOn },
            { key: 'email', label: t('ui.rep.email'), icon: <Mail className="size-4 text-ink-3" aria-hidden />, href: `/reports/view/${r.id}?send=email`, hidden: !sendable },
        ];
    };

    const reload = () => router.reload();

    const cancelOrder = async () => {
        const r = await confirm({ title: t('cn.order.cancelTitle', { no: order.order_no }), description: t('cn.order.cancelDesc'), danger: true, confirmLabel: t('cn.order.cancelDo'), reason: { required: true, minLength: 3 } });
        if (!r.confirmed) return;
        try {
            await api.post(`/lab/orders/${order.id}/cancel`, { reason: r.reason });
            toast.success(t('cn.order.cancelled'));
            reload();
        } catch (e) {
            toast.error(e instanceof HttpError ? reasonText(e.reason, e.message) : t('common.error'));
        }
    };
    const cancelItem = async (item: OrderItemRow) => {
        const r = await confirm({ title: t('cn.order.removeItemTitle', { name: item.test_name }), danger: true, confirmLabel: t('cn.order.removeItemDo'), reason: { required: true, minLength: 3 } });
        if (!r.confirmed) return;
        try {
            await api.post(`/lab/orders/${order.id}/items/${item.id}/cancel`, { reason: r.reason });
            toast.success(t('cn.order.itemRemoved'));
            reload();
        } catch (e) {
            toast.error(e instanceof HttpError ? reasonText(e.reason, e.message) : t('common.error'));
        }
    };

    const title = `${t('cn.order.title')} ${order.order_no}`;
    const facts = [
        { key: 'source', label: t('cn.order.source'), value: t(`cn.source.${order.source}` as 'cn.source.walk_in') },
        { key: 'referrer', label: t('cn.order.referrer'), value: order.referrer?.name },
        { key: 'centre', label: t('cn.order.centre'), value: order.centre?.name },
        { key: 'corporate', label: t('cn.order.corporate'), value: order.corporate?.name },
        { key: 'home', label: t('cn.order.home'), value: order.home_visit ? `${order.home_visit.address} · ${formatDate(order.home_visit.scheduled_date)}` : null },
        { key: 'notes', label: t('cn.order.notes'), value: order.clinical_notes },
    ].filter((f) => f.value);

    return (
        <AppLayout
            title={title}
            subtitle={
                <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
                    {order.patient ? (
                        <>
                            {can('patients.view') ? <Link href={`/patients/${order.patient.id}`} className="text-[14px] font-medium text-accent hover:underline">{order.patient.name}</Link> : <span className="text-[14px] font-medium text-ink">{order.patient.name}</span>}
                            <span><span className="ltr-iso">{order.patient.mrn}</span>{order.patient.sex ? ` · ${t(`patient.${order.patient.sex}` as 'patient.male')}` : ''}{order.patient.dob ? <> · {ageLabel(order.patient.dob)} · {t('ux.banner.dob')} {formatDate(order.patient.dob)}</> : null}</span>
                        </>
                    ) : null}
                    {order.priority !== 'routine' ? <Badge tone={order.priority === 'stat' ? 'danger' : 'warning'}>{priorityLabel(order.priority)}</Badge> : null}
                    {cancelled ? <StatusBadge group="order" status={order.status} /> : null}
                </span>
            }
            actions={
                <div className="no-print flex items-center gap-2">
                    <PrintButton title={title} iconOnly />
                    {cancelled ? null : (
                        <RowActions
                            actions={[
                                { key: 'edit', label: t('cn.order.editTitle'), icon: <Pencil className="size-4 text-ink-3" aria-hidden />, onClick: () => setEditOpen(true), hidden: !can('orders.update') },
                                { key: 'add', label: t('cn.order.addTests'), icon: <Plus className="size-4 text-ink-3" aria-hidden />, onClick: () => setAddOpen(true), hidden: !can('orders.update') },
                                { key: 'cancel', label: t('cn.order.cancelDo'), icon: <Ban className="size-4" aria-hidden />, danger: true, onClick: () => void cancelOrder(), hidden: !can('orders.cancel') },
                            ]}
                        />
                    )}
                    {invoice && balance > 0 && !cancelled ? <Can perm="payments.create"><Button variant="primary" icon={<Banknote className="size-4" aria-hidden />} onClick={() => setPayOpen(true)} data-testid="take-payment">{t('cn.pay.take')}</Button></Can> : null}
                </div>
            }
        >
            <PrintHeader title={title} />
            {cancelled ? <p role="note" className="mb-5 rounded-xl bg-danger-soft px-4 py-3 text-[14px] text-danger">{t('cn.order.cancelledNote', { reason: order.cancel_reason ?? '' })}</p> : (
                <ol className="mb-5 flex flex-wrap items-center gap-x-2 gap-y-1.5 text-[13px]" aria-label={t('cn.order.progress')} data-testid="status-timeline">
                    {STEPS.map((s, i) => {
                        const passed = i < stepIdx || order.status === 'completed';
                        return (
                            <li key={s} aria-current={i === stepIdx ? 'step' : undefined} className={cn('flex items-center gap-1.5', i === stepIdx ? 'font-semibold text-ink' : 'text-ink-3')}>
                                {i > 0 ? <span className="me-0.5 h-px w-4 bg-line sm:w-8" aria-hidden /> : null}
                                <span className={cn('grid size-4 place-items-center rounded-full', passed ? 'bg-success-soft text-success' : i === stepIdx ? 'bg-accent-solid text-white' : 'bg-active')} aria-hidden>{passed ? <Check className="size-3" /> : <span className="size-1.5 rounded-full bg-current" />}</span>
                                {statusLabel(s)}
                            </li>
                        );
                    })}
                </ol>
            )}

            <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
                <div className="flex min-w-0 flex-col gap-5">
                    <Card className="divide-y divide-line">
                        <section className="p-5">
                            <SectionTitle action={<span className="text-[13px] text-ink-3" role="status">{t('cn.order.resultsProgress', { done, total: items.length })}</span>}>{t('cn.order.tests')}</SectionTitle>
                            <ul className="flex flex-col" data-testid="order-items">
                                {items.map((i) => (
                                    <li key={i.id} className={cn('flex min-h-11 items-center gap-x-3 border-b border-line py-1.5 last:border-0', i.parent_item_id && 'ps-6 text-ink-2')}>
                                        <span className="w-16 shrink-0 text-[13px] text-ink-3 max-sm:hidden"><span className="ltr-iso">{i.test_code}</span></span>
                                        <span className="min-w-0 flex-1 text-[14px]">{i.test_name}<span className="block text-xs text-ink-3 sm:hidden"><span className="ltr-iso">{i.test_code}</span></span></span>
                                        <span className="flex shrink-0 items-center gap-x-3 gap-y-1 max-sm:flex-col-reverse max-sm:items-end">
                                        <Badge tone={i.status === 'cancelled' ? 'danger' : ['approved', 'completed', 'released'].includes(i.status) ? 'success' : 'neutral'}>{statusLabel(i.status)}</Badge>
                                        <span className="w-24 text-end text-[14px] tabular-nums">{i.parent_item_id ? '' : money(i.net_price)}</span>
                                        </span>
                                        {can('orders.cancel') && !cancelled ? (
                                            <span className="no-print size-8 shrink-0">
                                                {!i.parent_item_id && i.status !== 'cancelled' ? <IconButton label={t('cn.order.removeItemTitle', { name: i.test_name })} onClick={() => void cancelItem(i)} className="size-8 text-ink-3 hover:text-danger" icon={<X className="size-4" aria-hidden />} /> : null}
                                            </span>
                                        ) : null}
                                    </li>
                                ))}
                            </ul>
                            {lines.length === 0 ? <EmptyState icon={FileText} title={t('cn.order.noItems')} /> : null}
                        </section>

                        <section className="p-5">
                            <SectionTitle>{t('cn.done.samples')}</SectionTitle>
                            {samples.length === 0 ? <p className="text-[14px] text-ink-3">{t('cn.order.noSamples')}</p> : (
                                <ul className="divide-y divide-line">
                                    {samples.map((s) => (
                                        <li key={s.id} className="flex items-center justify-between gap-3 py-2 text-[14px]">
                                            <span className="ltr-iso font-mono">{s.barcode}</span>
                                            <StatusBadge group="sample" status={s.status} />
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </section>

                        {can('reports.view') ? (
                            <section className="p-5" data-testid="report-card">
                                <SectionTitle action={<IssueReport orderId={order.id} version={order.status} onIssued={reload} />}>{t('cn.order.reports')}</SectionTitle>
                                {reports.length === 0 ? <p className="text-[14px] text-ink-3">{t('cn.order.noReports')}</p> : (
                                    <ul className="divide-y divide-line">
                                        {reports.map((r) => (
                                            <li key={r.id} className="flex flex-wrap items-center gap-x-3 gap-y-1 py-2 text-[14px]" data-testid="report-item">
                                                <span className="min-w-[10rem] flex-1">
                                                    <Link href={`/reports/view/${r.id}`} className="font-medium text-ink hover:underline" data-testid="report-view">{r.group_label?.trim() || t('ui.rep.full')}</Link>
                                                    <span className="block text-[12px] text-ink-3"><span className="ltr-iso">{r.report_no}</span>{r.version > 1 ? ` · v${r.version}` : ''}</span>
                                                </span>
                                                {r.held ? <Badge tone="warning">{t('cn.order.held')}</Badge> : <Badge tone={r.released_at ? 'success' : 'neutral'}>{r.released_at ? t('cn.order.released') : statusLabel(r.status)}</Badge>}
                                                {can('reports.print') ? <span className="flex items-center gap-3"><a className="text-[13px] font-medium text-accent hover:underline" target="_blank" rel="noopener noreferrer" href={`/reports/${r.id}/pdf`}>PDF</a><ReportPrintMenu reportId={r.id} size="sm" /></span> : null}
                                                <RowActions actions={sendActions(r)} />
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </section>
                        ) : null}
                    </Card>

                    <AiPanel orderId={order.id} />
                </div>

                <Card className="min-w-0 divide-y divide-line">
                    {invoice ? (
                        <section className="p-5" data-testid="invoice-card">
                            <SectionTitle action={<StatusBadge group="invoice" status={invoice.status} />}>
                                {can('invoices.view') ? <Link href={`/billing/invoices/${invoice.id}`} className="ltr-iso hover:underline">{invoice.invoice_no}</Link> : <span className="ltr-iso">{invoice.invoice_no}</span>}
                            </SectionTitle>
                            <dl className="flex flex-col gap-1.5 text-[14px]">
                                {Number(invoice.discount_total) > 0 ? (
                                    <>
                                        <div className="flex justify-between"><dt className="text-ink-3">{t('cn.order.subtotal')}</dt><dd className="tabular-nums">{money(invoice.subtotal)}</dd></div>
                                        <div className="flex justify-between"><dt className="text-ink-3">{t('cn.disc.manual')}</dt><dd className="tabular-nums text-success">-{money(invoice.discount_total)}</dd></div>
                                    </>
                                ) : null}
                                <div className="flex justify-between"><dt className="text-ink-3">{t('cn.order.total')}</dt><dd className="font-medium tabular-nums">{money(invoice.total)}</dd></div>
                                {invoice.payments.map((p) => (
                                    <div key={p.id} className="flex justify-between gap-3"><dt className="min-w-0 truncate text-ink-3">{methodLabel(p.method)} · <span className="ltr-iso">{p.receipt_no}</span></dt><dd className="tabular-nums">{money(p.amount)}</dd></div>
                                ))}
                                {invoice.payments.length !== 1 ? <div className="flex justify-between"><dt className="text-ink-3">{t('cn.invoice.paid')}</dt><dd className="tabular-nums">{money(invoice.amount_paid)}</dd></div> : null}
                                <div className="mt-1 flex justify-between border-t border-line pt-2.5 text-[15px] font-semibold"><dt>{t('cn.invoice.balance')}</dt><dd className={cn('tabular-nums', balance > 0 && 'text-danger')} data-testid="order-balance">{money(invoice.balance)}</dd></div>
                            </dl>
                            <div className="no-print mt-4"><PrintDocs invoiceId={invoice.id} orderId={order.id} size="sm" /></div>
                            <PaySheet open={payOpen} onClose={() => setPayOpen(false)} invoice={{ id: invoice.id, invoice_no: invoice.invoice_no, balance: invoice.balance }} onPaid={() => reload()} />
                        </section>
                    ) : null}
                    <section className="p-5">
                        <SectionTitle>{t('cn.order.details')}</SectionTitle>
                        <dl className="flex flex-col gap-3">
                            <KeyValue label={t('cn.order.date')}>{formatDate(order.ordered_at, true)}</KeyValue>
                            {facts.map((f) => <KeyValue key={f.key} label={f.label}>{f.value}</KeyValue>)}
                        </dl>
                    </section>
                </Card>
            </div>
            <EditSheet open={editOpen} onClose={() => setEditOpen(false)} order={order} onSaved={reload} />
            <AddTestsSheet open={addOpen} onClose={() => setAddOpen(false)} order={order} existing={items} onSaved={reload} userId={userId} />
        </AppLayout>
    );
}

function EditSheet({ open, onClose, order, onSaved }: { open: boolean; onClose: () => void; order: OrderDetail; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm({ priority: order.priority, clinical_notes: order.clinical_notes ?? '' });
    const [referrer, setReferrer] = useState<AsyncOption | null>(order.referrer ? { value: order.referrer.id, label: order.referrer.name } : null);
    const [centre, setCentre] = useState<AsyncOption | null>(order.centre ? { value: order.centre.id, label: order.centre.name } : null);
    const save = async () => {
        try {
            await form.submit('PATCH', `/lab/orders/${order.id}`, { referrer_id: referrer?.value ?? null, collection_centre_id: centre?.value ?? null, clinical_notes: form.data.clinical_notes || null });
            toast.success(t('cn.order.updated'));
            onSaved();
            onClose();
        } catch {
            /* in form */
        }
    };
    return (
        <Sheet open={open} onClose={onClose} title={t('cn.order.editTitle')} description={t('cn.order.editDesc')} footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={form.processing} onClick={() => void save()}>{t('common.save')}</Button></>}>
            <div className="flex flex-col gap-4">
                <FormAlert message={form.formError ? reasonText(form.reason, form.formError) : null} />
                <Select label={t('cn.order.priority')} value={form.data.priority} onChange={(e) => form.set('priority', e.target.value)} options={(['routine', 'urgent', 'stat'] as const).map((p) => ({ value: p, label: priorityLabel(p) }))} />
                <AsyncSelect label={t('cn.order.referrer')} value={referrer} onChange={setReferrer} loader={referrerLoader} minChars={1} />
                <AsyncSelect label={t('cn.order.centre')} value={centre} onChange={setCentre} loader={centreLoader} minChars={1} />
                <Textarea label={t('cn.order.notes')} rows={3} value={form.data.clinical_notes} onChange={(e) => form.set('clinical_notes', e.target.value)} />
            </div>
        </Sheet>
    );
}

function AddTestsSheet({ open, onClose, order, existing, onSaved, userId }: { open: boolean; onClose: () => void; order: OrderDetail; existing: OrderItemRow[]; onSaved: () => void; userId: string }) {
    const { t } = useI18n();
    const toast = useToast();
    const [added, setAdded] = useState<CatalogItem[]>([]);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const selected = new Set<string>([...existing.filter((i) => i.test_id).map((i) => `test:${i.test_id}`), ...added.map((i) => `${i.type}:${i.id}`)]);
    const save = async () => {
        setBusy(true);
        setError(null);
        try {
            await api.patch(`/lab/orders/${order.id}`, { items: added.map((i) => ({ type: i.type, id: i.id })) });
            toast.success(t('cn.order.updated'));
            setAdded([]);
            onSaved();
            onClose();
        } catch (e) {
            setError(e instanceof HttpError ? reasonText(e.reason, e.message) : t('common.error'));
        } finally {
            setBusy(false);
        }
    };
    return (
        <Sheet open={open} onClose={onClose} title={t('cn.order.addTests')} description={t('cn.order.addTestsDesc')} footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" disabled={added.length === 0} loading={busy} onClick={() => void save()}>{t('cn.order.addN', { n: added.length })}</Button></>}>
            <div className="flex flex-col gap-4">
                <FormAlert message={error} />
                <TestPicker selected={selected} onAdd={(i) => setAdded((a) => [...a, i])} priceListId={null} patientSex={order.patient?.sex ?? null} userId={userId} />
                {added.length > 0 ? <ul className="flex flex-wrap gap-1.5">{added.map((i) => <li key={i.id}><Badge tone="accent">{i.name}</Badge></li>)}</ul> : null}
            </div>
        </Sheet>
    );
}
