import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Banknote, Gift, Undo2 } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, Input, Select, Sheet, Textarea, useToast } from '@/components/ui';
import { FormAlert, MoneyInput, useApiForm } from '@/components/form';
import { ApprovalActions } from '@/components/counter/ApprovalActions';
import { BillingTabs, KeyValue, PrintDocs, SectionTitle, StatusBadge } from '@/components/counter/CounterBits';
import { PaySheet } from '@/components/counter/PaySheet';
import { PrintButton, PrintHeader } from '@/components/print';
import { Can } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { methodLabel, reasonText, useMoney } from '@/lib/counter';
import { PAYMENT_METHODS, type ApprovalRow } from '@/types/counter';

interface Props {
    invoice: {
        id: string;
        invoice_no: string;
        order_id: string;
        status: string;
        subtotal: string;
        discount_total: string;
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
    refunds: Array<{ id: string; refund_no: string; payment_id: string; method: string; amount: string; reason: string; refunded_at: string }>;
    approvals: ApprovalRow[];
}

export default function InvoiceShow({ invoice, refunds, approvals }: Props) {
    const { t } = useI18n();
    const money = useMoney();
    const [payOpen, setPayOpen] = useState(false);
    const [refundFor, setRefundFor] = useState<Props['invoice']['payments'][number] | null>(null);
    const [waiveOpen, setWaiveOpen] = useState(false);
    const balance = Number(invoice.balance);
    const reload = () => router.reload();
    const refundedOf = (pid: string) => refunds.filter((r) => r.payment_id === pid).reduce((s, r) => s + Number(r.amount), 0);

    return (
        <AppLayout title={`${t('cn.invoice.title')} ${invoice.invoice_no}`} actions={<span className="no-print"><PrintButton title={invoice.invoice_no} iconOnly /></span>}>
            <BillingTabs />
            <PrintHeader title={`${t('cn.invoice.title')} ${invoice.invoice_no}`} />
            <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,24rem)]">
                <div className="flex min-w-0 flex-col gap-5">
                    <Card className="p-5 sm:p-6">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div className="flex items-center gap-2">
                                <h2 className="ltr-iso text-xl font-semibold tabular-nums">{invoice.invoice_no}</h2>
                                <StatusBadge group="invoice" status={invoice.status} />
                            </div>
                            <Link href={`/orders/${invoice.order_id}`} className="text-[14px] text-accent underline">{t('cn.invoice.order')}</Link>
                        </div>
                        <dl className="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-4">
                            <KeyValue label={t('cn.order.date')}>{formatDate(invoice.created_at, true)}</KeyValue>
                            <KeyValue label={t('cn.invoice.due')}>{invoice.due_date ? formatDate(invoice.due_date) : ''}</KeyValue>
                            <KeyValue label={t('cn.order.total')}>{money(invoice.total)}</KeyValue>
                            <KeyValue label={t('cn.invoice.balance')}><span className={balance > 0 ? 'font-semibold text-danger' : ''} data-testid="invoice-balance">{money(invoice.balance)}</span></KeyValue>
                        </dl>
                        <ul className="mt-5 flex flex-col" data-testid="invoice-lines">
                            {invoice.invoice_items.map((l) => (
                                <li key={l.id} className="flex items-center gap-3 border-b border-line py-2.5 text-[14px] last:border-0">
                                    <span className="min-w-0 flex-1">{l.description}</span>
                                    {Number(l.discount_amount) > 0 ? <span className="text-xs text-success">-{money(l.discount_amount)}</span> : null}
                                    <span className="w-28 text-end tabular-nums">{money(l.line_total)}</span>
                                </li>
                            ))}
                        </ul>
                        {invoice.discounts.length > 0 ? (
                            <ul className="mt-3 flex flex-col gap-1.5">
                                {invoice.discounts.map((d) => <li key={d.id} className="flex justify-between rounded-lg bg-surface-2 px-3 py-2 text-[13px]"><span>{d.source} · {d.reason}</span><span className="tabular-nums text-success">-{money(d.amount)}</span></li>)}
                            </ul>
                        ) : null}
                    </Card>

                    <Card className="p-5 sm:p-6">
                        <SectionTitle>{t('cn.invoice.payments')}</SectionTitle>
                        {invoice.payments.length === 0 ? <p className="text-[14px] text-ink-3">{t('cn.invoice.noPayments')}</p> : (
                            <ul className="flex flex-col" data-testid="payments">
                                {invoice.payments.map((p) => {
                                    const refunded = refundedOf(p.id);
                                    const left = Number(p.amount) - refunded;
                                    return (
                                        <li key={p.id} className="flex flex-col gap-1.5 border-b border-line py-3 text-[14px] last:border-0">
                                            <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
                                                <span className="ltr-iso font-medium whitespace-nowrap">{p.receipt_no}</span>
                                                <span className="flex items-center gap-2">
                                                    {refunded > 0 ? <Badge tone="warning">{t('cn.invoice.refunded', { amount: money(refunded.toFixed(2)) })}</Badge> : null}
                                                    <span className="font-semibold tabular-nums">{money(p.amount)}</span>
                                                </span>
                                            </div>
                                            <p className="text-ink-2">{methodLabel(p.method)} · {formatDate(p.received_at, true)}{p.reference ? ` · ${p.reference}` : ''}</p>
                                            <div className="no-print flex flex-wrap items-center gap-3">
                                                {p.status === 'posted' && left > 0 ? <Can perm="payments.create"><Button size="sm" icon={<Undo2 className="size-4" aria-hidden />} onClick={() => setRefundFor(p)} data-testid="request-refund">{t('cn.refund.request')}</Button></Can> : null}
                                                <a href={`/print/receipt?payment_id=${p.id}`} target="_blank" rel="noopener noreferrer" className="text-accent underline">{t('cn.print.receipt')}</a>
                                            </div>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </Card>

                    {approvals.length > 0 ? (
                        <Card className="p-5 sm:p-6" data-testid="invoice-approvals">
                            <SectionTitle>{t('cn.tab.approvals')}</SectionTitle>
                            <ul className="flex flex-col gap-2">
                                {approvals.map((a) => (
                                    <li key={a.id} className="flex flex-wrap items-center gap-3 rounded-xl bg-surface-2 px-4 py-3 text-[14px]">
                                        <Badge tone="accent">{t(`cn.kind.${a.kind}` as 'cn.kind.refund')}</Badge>
                                        <span className="min-w-0 flex-1">{a.reason}{a.payload.amount ? ` · ${money(String(a.payload.amount))}` : ''}</span>
                                        <StatusBadge group="approval" status={a.status} />
                                        <ApprovalActions approval={a} onDone={reload} />
                                    </li>
                                ))}
                            </ul>
                        </Card>
                    ) : null}
                </div>
                <aside className="flex min-w-0 flex-col gap-5">
                    <Card className="p-5 sm:p-6">
                        <dl className="flex flex-col gap-1.5 text-[14px]">
                            <div className="flex justify-between"><dt className="text-ink-3">{t('cn.order.subtotal')}</dt><dd className="tabular-nums">{money(invoice.subtotal)}</dd></div>
                            <div className="flex justify-between"><dt className="text-ink-3">{t('cn.disc.manual')}</dt><dd className="tabular-nums">-{money(invoice.discount_total)}</dd></div>
                            <div className="flex justify-between font-semibold"><dt>{t('cn.order.total')}</dt><dd className="tabular-nums">{money(invoice.total)}</dd></div>
                            <div className="flex justify-between"><dt className="text-ink-3">{t('cn.invoice.paid')}</dt><dd className="tabular-nums text-success">{money(invoice.amount_paid)}</dd></div>
                            <div className="flex justify-between text-base font-semibold"><dt>{t('cn.invoice.balance')}</dt><dd className="tabular-nums">{money(invoice.balance)}</dd></div>
                        </dl>
                        <div className="no-print mt-4 flex flex-col gap-3">
                            {balance > 0 ? (
                                <>
                                    <Can perm="payments.create"><Button variant="primary" icon={<Banknote className="size-4" aria-hidden />} onClick={() => setPayOpen(true)} data-testid="take-payment">{t('cn.pay.take')}</Button></Can>
                                    <Can perm="waivers.request"><Button icon={<Gift className="size-4" aria-hidden />} onClick={() => setWaiveOpen(true)}>{t('cn.waive.title')}</Button></Can>
                                </>
                            ) : null}
                            <PrintDocs invoiceId={invoice.id} orderId={invoice.order_id} />
                        </div>
                    </Card>
                    {refunds.length > 0 ? (
                        <Card className="p-5 sm:p-6">
                            <SectionTitle>{t('cn.refund.title')}</SectionTitle>
                            <ul className="flex flex-col gap-1.5" data-testid="refunds">
                                {refunds.map((r) => <li key={r.id} className="flex justify-between rounded-lg bg-surface-2 px-3 py-2 text-[13px]"><span><span className="ltr-iso">{r.refund_no}</span> · {methodLabel(r.method)}</span><span className="tabular-nums text-danger">-{money(r.amount)}</span></li>)}
                            </ul>
                        </Card>
                    ) : null}
                </aside>
            </div>
            <PaySheet open={payOpen} onClose={() => setPayOpen(false)} invoice={{ id: invoice.id, invoice_no: invoice.invoice_no, balance: invoice.balance }} onPaid={reload} />
            {refundFor ? <RefundSheet payment={refundFor} refundedSoFar={refundedOf(refundFor.id)} onClose={() => setRefundFor(null)} onDone={reload} /> : null}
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
        <Sheet open onClose={onClose} placement="center" title={t('cn.refund.title')} description={t('cn.refund.desc', { receipt: payment.receipt_no, amount: money(left) })} footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={form.processing} onClick={() => void save()} data-testid="send-refund">{t('cn.refund.send')}</Button></>}>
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
        <Sheet open={open} onClose={onClose} placement="center" title={t('cn.waive.title')} description={t('cn.waive.desc')} footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={form.processing} onClick={() => void save()}>{t('cn.waive.send')}</Button></>}>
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

