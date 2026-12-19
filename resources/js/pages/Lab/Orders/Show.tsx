import { useEffect, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { Ban, Banknote, Check, FileText, Pencil, Plus, XCircle } from 'lucide-react';
import { ReportPrintMenu } from '@/components/print/ReportPrintMenu';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, EmptyState, Select, Sheet, Textarea, useToast } from '@/components/ui';
import { AiPanel } from '@/components/ai/AiPanel';
import { AsyncSelect, endpointLoader, FormAlert, useApiForm, useConfirm, type AsyncOption } from '@/components/form';
import { KeyValue, PrintDocs, SectionTitle, StatusBadge } from '@/components/counter/CounterBits';
import { TestPicker } from '@/components/counter/TestPicker';
import { PaySheet } from '@/components/counter/PaySheet';
import { PrintButton, PrintHeader } from '@/components/print';
import { api, HttpError } from '@/lib/http';
import { Can, usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { methodLabel, priorityLabel, reasonText, statusLabel, useMoney } from '@/lib/counter';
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
interface ReportRow {
    id: string;
    report_no: string;
    version: number;
    status: string;
    held: boolean;
    released_at: string | null;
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
        api.get<{ data: ReportRow[] }>('/reports/list', { 'filter[order_id]': order.id }).then((r) => setReports(r.data)).catch(() => undefined);
    }, [order.id, can]);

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

    return (
        <AppLayout
            title={`${t('cn.order.title')} ${order.order_no}`}
            actions={
                <div className="no-print flex items-center gap-2">
                    <PrintButton title={`${t('cn.order.title')} ${order.order_no}`} iconOnly />
                </div>
            }
        >
            <PrintHeader title={`${t('cn.order.title')} ${order.order_no}`} />
            <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,24rem)]">
                <div className="flex min-w-0 flex-col gap-5">
                    <Card className="p-5 sm:p-6">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div className="min-w-0">
                                <div className="flex flex-wrap items-center gap-2">
                                    <h2 className="ltr-iso text-xl font-semibold tabular-nums text-ink">{order.order_no}</h2>
                                    <StatusBadge group="order" status={order.status} />
                                    {order.priority !== 'routine' ? <Badge tone={order.priority === 'stat' ? 'danger' : 'warning'}>{priorityLabel(order.priority)}</Badge> : null}
                                </div>
                                <p className="mt-1 text-[14px] text-ink-3">{formatDate(order.ordered_at, true)}</p>
                            </div>
                            <div className="no-print flex flex-wrap gap-2">
                                <Can perm="orders.update">{!cancelled ? <Button icon={<Pencil className="size-4" aria-hidden />} onClick={() => setEditOpen(true)}>{t('cn.edit')}</Button> : null}</Can>
                                <Can perm="orders.update">{!cancelled ? <Button icon={<Plus className="size-4" aria-hidden />} onClick={() => setAddOpen(true)}>{t('cn.order.addTests')}</Button> : null}</Can>
                                <Can perm="orders.cancel">{!cancelled ? <Button variant="danger" icon={<Ban className="size-4" aria-hidden />} onClick={() => void cancelOrder()}>{t('cn.order.cancelDo')}</Button> : null}</Can>
                            </div>
                        </div>
                        {cancelled ? <p role="note" className="mt-4 rounded-xl bg-danger-soft px-4 py-3 text-[14px] text-danger">{t('cn.order.cancelledNote', { reason: order.cancel_reason ?? '' })}</p> : (
                            <ol className="mt-5 flex flex-wrap gap-2" aria-label={t('cn.order.progress')} data-testid="status-timeline">
                                {STEPS.map((s, i) => (
                                    <li key={s} aria-current={i === stepIdx ? 'step' : undefined} className={cn('flex items-center gap-2 rounded-full px-3 py-1.5 text-[14px] font-medium', i < stepIdx ? 'bg-success-soft text-success' : i === stepIdx ? 'bg-accent-soft text-accent' : 'bg-active text-ink-2')}>
                                        {i < stepIdx ? <Check className="size-3.5" aria-hidden /> : <span className="size-1.5 rounded-full bg-current" aria-hidden />}
                                        {statusLabel(s)}
                                    </li>
                                ))}
                            </ol>
                        )}
                        <dl className="mt-5 grid grid-cols-2 gap-4 sm:grid-cols-3">
                            <KeyValue label={t('cn.order.patient')}>{order.patient ? <Link href={`/patients/${order.patient.id}`} className="text-accent underline">{order.patient.name}</Link> : ''}</KeyValue>
                            <KeyValue label="MRN"><span className="ltr-iso">{order.patient?.mrn}</span></KeyValue>
                            <KeyValue label={t('ux.banner.dob')}>{order.patient?.dob ? <span className="ltr-iso">{formatDate(order.patient.dob)}</span> : '-'}</KeyValue>
                            <KeyValue label={t('cn.order.source')}>{t(`cn.source.${order.source}` as 'cn.source.walk_in')}</KeyValue>
                            <KeyValue label={t('cn.order.referrer')}>{order.referrer?.name}</KeyValue>
                            <KeyValue label={t('cn.order.centre')}>{order.centre?.name}</KeyValue>
                            <KeyValue label={t('cn.order.corporate')}>{order.corporate?.name}</KeyValue>
                            {order.home_visit ? <KeyValue className="col-span-2" label={t('cn.order.home')}>{order.home_visit.address} · {formatDate(order.home_visit.scheduled_date)}</KeyValue> : null}
                            {order.clinical_notes ? <KeyValue className="col-span-full" label={t('cn.order.notes')}>{order.clinical_notes}</KeyValue> : null}
                        </dl>
                    </Card>

                    <Card className="p-5 sm:p-6">
                        <SectionTitle action={<span className="text-[13px] text-ink-3">{t('cn.order.resultsProgress', { done, total: items.length })}</span>}>{t('cn.order.tests')}</SectionTitle>
                        <div className="mb-4 h-1.5 overflow-hidden rounded-full bg-active" role="progressbar" aria-valuemin={0} aria-valuemax={items.length} aria-valuenow={done} aria-label={t('cn.order.progress')}>
                            <div className="h-full bg-success" style={{ width: `${items.length ? (done / items.length) * 100 : 0}%` }} />
                        </div>
                        <ul className="flex flex-col" data-testid="order-items">
                            {items.map((i) => (
                                <li key={i.id} className={cn('flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-line py-2.5 last:border-0', i.parent_item_id && 'ps-6 text-ink-2')}>
                                    <span className="ltr-iso w-16 shrink-0 text-[13px] font-semibold text-ink-2">{i.test_code}</span>
                                    <span className="min-w-0 flex-1 text-[14px]">{i.test_name}</span>
                                    <Badge tone={i.status === 'cancelled' ? 'danger' : 'neutral'}>{statusLabel(i.status)}</Badge>
                                    <span className="w-24 text-end text-[14px] tabular-nums">{i.parent_item_id ? '' : money(i.net_price)}</span>
                                    {!i.parent_item_id && !cancelled && i.status !== 'cancelled' ? (
                                        <Can perm="orders.cancel"><button type="button" aria-label={t('cn.order.removeItemTitle', { name: i.test_name })} onClick={() => void cancelItem(i)} className="no-print grid size-8 place-items-center rounded-full text-ink-3 hover:bg-hover hover:text-danger"><XCircle className="size-4" aria-hidden /></button></Can>
                                    ) : null}
                                </li>
                            ))}
                        </ul>
                        {lines.length === 0 ? <EmptyState icon={FileText} title={t('cn.order.noItems')} /> : null}
                    </Card>

                    <AiPanel orderId={order.id} />
                </div>

                <aside className="flex min-w-0 flex-col gap-5">
                    {invoice ? (
                        <Card className="p-5 sm:p-6" data-testid="invoice-card">
                            <SectionTitle action={<StatusBadge group="invoice" status={invoice.status} />}>
                                <Link href={`/billing/invoices/${invoice.id}`} className="ltr-iso hover:underline">{invoice.invoice_no}</Link>
                            </SectionTitle>
                            <dl className="flex flex-col gap-1.5 text-[14px]">
                                <div className="flex justify-between"><dt className="text-ink-3">{t('cn.order.subtotal')}</dt><dd className="tabular-nums">{money(invoice.subtotal)}</dd></div>
                                {Number(invoice.discount_total) > 0 ? <div className="flex justify-between"><dt className="text-ink-3">{t('cn.disc.manual')}</dt><dd className="tabular-nums text-success">-{money(invoice.discount_total)}</dd></div> : null}
                                <div className="flex justify-between font-semibold"><dt>{t('cn.order.total')}</dt><dd className="tabular-nums">{money(invoice.total)}</dd></div>
                                <div className="flex justify-between"><dt className="text-ink-3">{t('cn.invoice.paid')}</dt><dd className="tabular-nums text-success">{money(invoice.amount_paid)}</dd></div>
                                <div className="flex justify-between font-semibold"><dt>{t('cn.invoice.balance')}</dt><dd className={`tabular-nums ${balance > 0 ? 'text-danger' : ''}`} data-testid="order-balance">{money(invoice.balance)}</dd></div>
                            </dl>
                            {invoice.payments.length > 0 ? (
                                <ul className="mt-4 flex flex-col gap-1.5">
                                    {invoice.payments.map((p) => (
                                        <li key={p.id} className="flex justify-between rounded-lg bg-surface-2 px-3 py-2 text-[13px]"><span><span className="ltr-iso">{p.receipt_no}</span> · {methodLabel(p.method)}</span><span className="tabular-nums">{money(p.amount)}</span></li>
                                    ))}
                                </ul>
                            ) : null}
                            <div className="no-print mt-4 flex flex-col gap-3">
                                {balance > 0 && !cancelled ? <Can perm="payments.create"><Button variant="primary" icon={<Banknote className="size-4" aria-hidden />} onClick={() => setPayOpen(true)} data-testid="take-payment">{t('cn.pay.take')}</Button></Can> : null}
                                <PrintDocs invoiceId={invoice.id} orderId={order.id} />
                            </div>
                            <PaySheet open={payOpen} onClose={() => setPayOpen(false)} invoice={{ id: invoice.id, invoice_no: invoice.invoice_no, balance: invoice.balance }} onPaid={() => reload()} />
                        </Card>
                    ) : null}

                    <Card className="p-5 sm:p-6">
                        <SectionTitle>{t('cn.done.samples')}</SectionTitle>
                        {samples.length === 0 ? <p className="text-[14px] text-ink-3">{t('cn.order.noSamples')}</p> : (
                            <ul className="flex flex-col gap-1.5">
                                {samples.map((s) => (
                                    <li key={s.id} className="flex items-center justify-between rounded-lg bg-surface-2 px-3 py-2 text-[14px]">
                                        <span className="ltr-iso font-mono">{s.barcode}</span>
                                        <StatusBadge group="sample" status={s.status} />
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Card>

                    {can('reports.view') ? (
                        <Card className="p-5 sm:p-6" data-testid="report-card">
                            <SectionTitle>{t('cn.order.reports')}</SectionTitle>
                            {reports.length === 0 ? <p className="text-[14px] text-ink-3">{t('cn.order.noReports')}</p> : (
                                <ul className="flex flex-col gap-1.5">
                                    {reports.map((r) => (
                                        <li key={r.id} className="flex items-center justify-between gap-2 rounded-lg bg-surface-2 px-3 py-2 text-[14px]">
                                            <span className="ltr-iso">{r.report_no}</span>
                                            {r.held ? <Badge tone="warning">{t('cn.order.held')}</Badge> : <Badge tone={r.released_at ? 'success' : 'neutral'}>{r.released_at ? t('cn.order.released') : statusLabel(r.status)}</Badge>}
                                            {can('reports.print') ? <span className="flex items-center gap-3"><a className="text-accent underline" target="_blank" rel="noopener noreferrer" href={`/reports/${r.id}/pdf`}>PDF</a><ReportPrintMenu reportId={r.id} size="sm" /></span> : null}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Card>
                    ) : null}
                </aside>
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
