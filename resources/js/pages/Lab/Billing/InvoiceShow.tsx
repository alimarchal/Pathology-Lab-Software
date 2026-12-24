import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Percent, Banknote, FileText, Gift, ListChecks, Printer, Receipt, Tags, Undo2 } from 'lucide-react';
import { DiscountFields, NO_DISCOUNT, discountBody } from '@/components/counter/DiscountFields';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Input, Select, Sheet, Textarea, useToast } from '@/components/ui';
import { RowActions } from '@/components/datalist/RowActions';
import { FormAlert, MoneyInput, useApiForm } from '@/components/form';
import { ApprovalActions } from '@/components/counter/ApprovalActions';
import { DocLink, StatusBadge } from '@/components/counter/CounterBits';
import { PaySheet } from '@/components/counter/PaySheet';
import { Panel, TH } from '@/components/finance/bits';
import { PrintHeader, usePrint } from '@/components/print';
import { PrintPreviewSheet } from '@/components/print/PrintPreviewSheet';
import { cn } from '@/lib/cn';
import { Can, usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { methodLabel, reasonText, statusLabel, useMoney } from '@/lib/counter';
import { PAYMENT_METHODS, type ApprovalRow } from '@/types/counter';

interface Props {
    invoice: {
        id: string;
        invoice_no: string;
        order_id: string;
        status: string;
        subtotal: string;
        discount_total: string;
        insurer_share?: string;
        tax_total: string;
        total: string;
        amount_paid: string;
        balance: string;
        due_date: string | null;
        created_at: string;
        invoice_items: Array<{ id: string; description: string; quantity: string; unit_price: string; discount_amount: string; line_total: string }>;
        payments: Array<{ id: string; receipt_no: string; method: string; amount: string; status: string; received_at: string; reference: string | null }>;
        discounts: Array<{ id: string; amount: string; mode: string; reason: string; source: string }>;
    };
    patient: { id: string; name: string; mrn: string } | null;
    refunds: Array<{ id: string; refund_no: string; payment_id: string; method: string; amount: string; reason: string; refunded_at: string }>;
    approvals: ApprovalRow[];
}

export default function InvoiceShow({ invoice, patient, refunds, approvals }: Props) {
    const { t } = useI18n();
    const { can } = usePermission();
    const money = useMoney();
    const { print } = usePrint();
    const [payOpen, setPayOpen] = useState(false);
    const [refundFor, setRefundFor] = useState<Props['invoice']['payments'][number] | null>(null);
    const [waiveOpen, setWaiveOpen] = useState(false);
    const [discOpen, setDiscOpen] = useState(false);
    const [receipt, setReceipt] = useState(false);
    const due = Number(invoice.balance) > 0 && invoice.status !== 'void';
    const reload = () => router.reload();
    const refundedOf = (pid: string) => refunds.filter((r) => r.payment_id === pid).reduce((s, r) => s + Number(r.amount), 0);
    const canPrint = can('invoices.print');
    const title = `${t('cn.invoice.title')} ${invoice.invoice_no}`;

    const subtitle = (
        <span className="flex flex-wrap items-center gap-x-3 gap-y-1">
            <StatusBadge group="invoice" status={invoice.status} />
            {patient ? <span>{can('patients.view') ? <Link href={`/patients/${patient.id}`} className="font-medium text-ink hover:underline">{patient.name}</Link> : <span className="font-medium text-ink">{patient.name}</span>} <span className="ltr-iso">{patient.mrn}</span></span> : null}
            <span>{formatDate(invoice.created_at, true)}</span>
            {invoice.due_date ? <span>{t('cn.invoice.due')} {formatDate(invoice.due_date)}</span> : null}
        </span>
    );
    const actions = (
        <>
            <RowActions
                label={t('cn.col.actions')}
                actions={[
                    { key: 'receipt', label: t('cn.print.receipt'), icon: <Receipt className="size-4 text-ink-3" aria-hidden />, onClick: () => setReceipt(true), hidden: !canPrint },
                    { key: 'labels', label: t('cn.print.labels'), icon: <Tags className="size-4 text-ink-3" aria-hidden />, onClick: () => window.open(`/print/labels?order_id=${invoice.order_id}`, '_blank', 'noopener'), hidden: !can('samples.print_label') },
                    { key: 'page', label: t('fin.printPage'), icon: <Printer className="size-4 text-ink-3" aria-hidden />, onClick: () => print({ orientation: 'auto', title: invoice.invoice_no }) },
                    { key: 'order', label: t('cn.invoice.order'), icon: <ListChecks className="size-4 text-ink-3" aria-hidden />, href: `/orders/${invoice.order_id}`, hidden: !can('orders.view') },
                    { key: 'discount', label: t('dsc.give'), icon: <Percent className="size-4 text-ink-3" aria-hidden />, onClick: () => setDiscOpen(true), hidden: !due || !can('discounts.apply') || Number(invoice.insurer_share ?? 0) > 0 },
                    { key: 'waive', label: t('cn.waive.title'), icon: <Gift className="size-4 text-ink-3" aria-hidden />, onClick: () => setWaiveOpen(true), hidden: !due || !can('waivers.request') },
                ]}
            />
            {canPrint ? <DocLink preview="invoice" href={`/print/invoices/${invoice.id}`} icon={<FileText className="size-4" aria-hidden />}>{t('cn.print.invoice')}</DocLink> : null}
            {due ? <Can perm="payments.create"><Button variant="primary" icon={<Banknote className="size-4" aria-hidden />} onClick={() => setPayOpen(true)} data-testid="take-payment">{t('cn.pay.take')}</Button></Can> : null}
        </>
    );
    const total = (label: string, value: string, cls?: string, testId?: string) => (
        <tr key={label} className={cls}>
            <td className="px-4 py-1 sm:px-6">{label}</td>
            <td className="max-sm:hidden" colSpan={2} />
            <td className="px-4 py-1 text-end whitespace-nowrap tabular-nums sm:px-6" data-testid={testId}><span className="ltr-iso">{value}</span></td>
        </tr>
    );

    return (
        <AppLayout title={title} subtitle={subtitle} actions={actions}>
            <PrintHeader
                title={title}
                filters={[
                    ...(patient ? [{ label: t('cn.order.patient'), value: `${patient.name} ${patient.mrn}` }] : []),
                    { label: t('cn.order.date'), value: formatDate(invoice.created_at, true) },
                    ...(invoice.due_date ? [{ label: t('cn.invoice.due'), value: formatDate(invoice.due_date) }] : []),
                    { label: t('cn.col.status'), value: statusLabel(invoice.status) },
                ]}
            />
            <div className="flex flex-col gap-5">
                <Panel title={t('fin.inv.tests')}>
                    <table className="w-full text-[14px]" data-testid="invoice-lines">
                        <caption className="sr-only">{t('fin.inv.tests')}</caption>
                        <thead>
                            <tr>
                                <th scope="col" className={cn(TH, 'px-4 text-start sm:px-6')}>{t('fin.inv.test')}</th>
                                <th scope="col" className={cn(TH, 'px-3 text-end max-sm:hidden')}>{t('fin.inv.price')}</th>
                                <th scope="col" className={cn(TH, 'px-3 text-end max-sm:hidden')}>{t('cn.disc.manual')}</th>
                                <th scope="col" className={cn(TH, 'px-4 text-end sm:px-6')}>{t('cn.pay.amount')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {invoice.invoice_items.map((l) => (
                                <tr key={l.id} className="border-b border-line">
                                    <td className="px-4 py-2.5 sm:px-6">
                                        {l.description}{Number(l.quantity) !== 1 ? <span className="ltr-iso text-ink-3"> x {Number(l.quantity)}</span> : null}
                                        {Number(l.discount_amount) > 0 ? <span className="block text-[12.5px] text-success sm:hidden"><span className="ltr-iso">-{money(l.discount_amount)}</span></span> : null}
                                    </td>
                                    <td className="px-3 py-2.5 text-end whitespace-nowrap tabular-nums max-sm:hidden">{money(l.unit_price)}</td>
                                    <td className="px-3 py-2.5 text-end whitespace-nowrap text-success tabular-nums max-sm:hidden">{Number(l.discount_amount) > 0 ? <span className="ltr-iso">-{money(l.discount_amount)}</span> : null}</td>
                                    <td className="px-4 py-2.5 text-end whitespace-nowrap tabular-nums sm:px-6">{money(l.line_total)}</td>
                                </tr>
                            ))}
                        </tbody>
                        <tfoot className="text-ink-2 before:block before:h-2 after:block after:h-2">
                            {Number(invoice.discount_total) > 0 || Number(invoice.tax_total) > 0 ? total(t('cn.order.subtotal'), money(invoice.subtotal)) : null}
                            {Number(invoice.discount_total) > 0 ? total(`${t('cn.disc.manual')}${invoice.discounts.length > 0 ? ` (${invoice.discounts.map((d) => d.reason).filter(Boolean).join(', ')})` : ''}`, `-${money(invoice.discount_total)}`) : null}
                            {Number(invoice.tax_total) > 0 ? total(t('fin.inv.tax'), money(invoice.tax_total)) : null}
                            {total(t('cn.order.total'), money(invoice.total), 'font-semibold text-ink')}
                            {total(t('cn.invoice.paid'), money(invoice.amount_paid))}
                            {total(t('cn.invoice.balance'), money(invoice.balance), cn('text-[15px] font-semibold', due ? 'text-danger' : 'text-ink'), 'invoice-balance')}
                        </tfoot>
                    </table>
                </Panel>

                <Panel title={t('cn.invoice.payments')}>
                    {invoice.payments.length === 0 ? <p className="px-4 py-2 text-[14px] text-ink-3 sm:px-6">{t('cn.invoice.noPayments')}</p> : (
                        <ul className="divide-y divide-line" data-testid="payments">
                            {invoice.payments.map((p) => {
                                const refunded = refundedOf(p.id);
                                const left = Number(p.amount) - refunded;
                                return (
                                    <li key={p.id} className="flex flex-wrap items-center gap-x-4 gap-y-1.5 px-4 py-2.5 text-[14px] sm:px-6">
                                        <span className="min-w-0 flex-1">
                                            <span className="ltr-iso font-medium whitespace-nowrap">{p.receipt_no}</span>
                                            <span className="block text-[13px] text-ink-3">{methodLabel(p.method)} · {formatDate(p.received_at, true)}{p.reference ? ` · ${p.reference}` : ''}</span>
                                        </span>
                                        {refunded > 0 ? <Badge tone="warning">{t('cn.invoice.refunded', { amount: money(refunded.toFixed(2)) })}</Badge> : null}
                                        <span className="order-first ms-auto font-semibold tabular-nums max-sm:order-none sm:order-last sm:w-32 sm:text-end">{money(p.amount)}</span>
                                        <span className="no-print flex items-center gap-1 max-sm:w-full">
                                            {canPrint ? <a href={`/print/receipt?payment_id=${p.id}`} target="_blank" rel="noopener noreferrer" className="rounded-md px-2 py-1 text-[13px] font-medium text-accent hover:underline max-sm:ps-0">{t('cn.print.receipt')}</a> : null}
                                            {p.status === 'posted' && left > 0 ? <Can perm="payments.create"><Button size="sm" variant="ghost" icon={<Undo2 className="size-4" aria-hidden />} onClick={() => setRefundFor(p)} data-testid="request-refund">{t('cn.refund.request')}</Button></Can> : null}
                                        </span>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                    {refunds.length > 0 ? (
                        <ul className="divide-y divide-line border-t border-line" aria-label={t('cn.refund.title')} data-testid="refunds">
                            {refunds.map((r) => (
                                <li key={r.id} className="flex items-center gap-4 px-4 py-2.5 text-[14px] sm:px-6">
                                    <span className="min-w-0 flex-1"><span className="ltr-iso font-medium">{r.refund_no}</span><span className="block text-[13px] text-ink-3">{t('cn.shift.refunded', { method: methodLabel(r.method) })} · {formatDate(r.refunded_at, true)}{r.reason ? ` · ${r.reason}` : ''}</span></span>
                                    <span className="font-semibold ltr-iso text-danger tabular-nums">-{money(r.amount)}</span>
                                </li>
                            ))}
                        </ul>
                    ) : null}
                </Panel>

                {approvals.length > 0 ? (
                    <Panel title={t('cn.tab.approvals')} data-testid="invoice-approvals">
                        <ul className="divide-y divide-line">
                            {approvals.map((a) => (
                                <li key={a.id} className="flex flex-wrap items-center gap-3 px-4 py-2.5 text-[14px] sm:px-6">
                                    <span className="min-w-0 flex-1"><span className="font-medium">{t(`cn.kind.${a.kind}` as 'cn.kind.refund')}{a.payload.amount ? ` · ${money(String(a.payload.amount))}` : ''}</span><span className="block text-[13px] text-ink-3">{a.reason}</span></span>
                                    <StatusBadge group="approval" status={a.status} />
                                    <ApprovalActions approval={a} onDone={reload} />
                                </li>
                            ))}
                        </ul>
                    </Panel>
                ) : null}
            </div>
            {receipt ? <PrintPreviewSheet open onClose={() => setReceipt(false)} url={`/print/receipt?invoice_id=${invoice.id}`} kind="receipt" /> : null}
            <PaySheet open={payOpen} onClose={() => setPayOpen(false)} invoice={{ id: invoice.id, invoice_no: invoice.invoice_no, balance: invoice.balance }} onPaid={reload} />
            {refundFor ? <RefundSheet payment={refundFor} refundedSoFar={refundedOf(refundFor.id)} onClose={() => setRefundFor(null)} onDone={reload} /> : null}
            {discOpen ? <DiscountSheet onClose={() => setDiscOpen(false)} invoiceId={invoice.id} balance={invoice.balance} onDone={reload} /> : null}
            <WaiveSheet open={waiveOpen} onClose={() => setWaiveOpen(false)} invoiceId={invoice.id} balance={invoice.balance} onDone={reload} />
        </AppLayout>
    );
}

/** Refund = a request that a DIFFERENT person with refund rights approves (maker-checker). */
function RefundSheet({ payment, refundedSoFar, onClose, onDone }: { payment: Props['invoice']['payments'][number]; refundedSoFar: number; onClose: () => void; onDone: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const money = useMoney();
    const left = (Number(payment.amount) - refundedSoFar).toFixed(2);
    const form = useApiForm({ amount: left, method: payment.method, reason: '' });
    const save = async () => {
        try {
            await form.submit('POST', '/lab/approvals', { kind: 'refund', subject_id: payment.id, reason: form.data.reason, payload: { amount: Number(form.data.amount), method: form.data.method } });
            toast.success(t('cn.refund.sent'));
            onDone();
            onClose();
        } catch {
            /* shown in form */
        }
    };
    return (
        <Sheet open onClose={onClose} title={t('cn.refund.title')} description={t('cn.refund.desc', { receipt: payment.receipt_no, amount: money(left) })} footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={form.processing} onClick={() => void save()} data-testid="send-refund">{t('cn.refund.send')}</Button></>}>
            <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); void save(); }}>
                <FormAlert message={form.formError ? reasonText(form.reason, form.formError) : null} />
                <MoneyInput label={t('cn.pay.amount')} value={form.data.amount} onChange={(v) => form.set('amount', v)} error={form.errors['payload.amount']} data-autofocus />
                <Select label={t('cn.refund.method')} value={form.data.method} onChange={(e) => form.set('method', e.target.value)} options={PAYMENT_METHODS.map((m) => ({ value: m, label: methodLabel(m) }))} />
                <Textarea label={t('cn.refund.reason')} rows={3} value={form.data.reason} onChange={(e) => form.set('reason', e.target.value)} error={form.errors.reason} required />
                <p className="text-xs text-ink-3">{t('cn.refund.makerChecker')}</p>
                <button type="submit" className="hidden" tabIndex={-1} aria-hidden />
            </form>
        </Sheet>
    );
}

function DiscountSheet({ onClose, invoiceId, balance, onDone }: { onClose: () => void; invoiceId: string; balance: string; onDone: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const money = useMoney();
    const form = useApiForm({});
    const [value, setValue] = useState(NO_DISCOUNT);
    const body = discountBody(value);
    const save = async () => {
        if (!body) return;
        try {
            const r = await form.submit<{ data: { applied: boolean } }>('POST', `/lab/invoices/${invoiceId}/discount`, body);
            toast.success(t(r.data.applied ? 'dsc.given' : 'dsc.sent'));
            onDone();
            onClose();
        } catch {
            /* in form */
        }
    };
    return (
        <Sheet open onClose={onClose} title={t('dsc.give')} description={t('dsc.giveDesc', { amount: money(balance) })} footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={form.processing} disabled={!body} onClick={() => void save()} data-testid="disc-save">{t('dsc.give')}</Button></>}>
            <div className="flex flex-col gap-4">
                <FormAlert message={form.formError ? reasonText(form.reason, form.formError) : null} />
                <DiscountFields value={value} onChange={setValue} />
            </div>
        </Sheet>
    );
}

function WaiveSheet({ open, onClose, invoiceId, balance, onDone }: { open: boolean; onClose: () => void; invoiceId: string; balance: string; onDone: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm({ category: 'charity', amount: balance, reason: '' });
    const save = async () => {
        try {
            if (form.data.category === 'owner') {
                await form.submit('POST', `/lab/invoices/${invoiceId}/waive`);
            } else {
                await form.submit('POST', '/lab/approvals', { kind: 'waiver', subject_id: invoiceId, reason: form.data.reason, payload: { category: form.data.category, amount: Number(form.data.amount) } });
            }
            toast.success(t('cn.waive.sent'));
            onDone();
            onClose();
        } catch {
            /* in form */
        }
    };
    return (
        <Sheet open={open} onClose={onClose} title={t('cn.waive.title')} description={t('cn.waive.desc')} footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={form.processing} onClick={() => void save()}>{t('cn.waive.send')}</Button></>}>
            <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); void save(); }}>
                <FormAlert message={form.formError ? reasonText(form.reason, form.formError) : null} />
                <Select label={t('cn.waive.category')} value={form.data.category} onChange={(e) => form.set('category', e.target.value)} options={['charity', 'staff', 'owner', 'other'].map((c) => ({ value: c, label: t(`cn.waive.${c}` as 'cn.waive.charity') }))} />
                <MoneyInput label={t('cn.pay.amount')} value={form.data.amount} onChange={(v) => form.set('amount', v)} error={form.errors.amount} />
                <Input label={t('cn.refund.reason')} value={form.data.reason} onChange={(e) => form.set('reason', e.target.value)} error={form.errors.reason} required />
                <button type="submit" className="hidden" tabIndex={-1} aria-hidden />
            </form>
        </Sheet>
    );
}
