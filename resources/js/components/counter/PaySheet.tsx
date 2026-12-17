import { useEffect, useState } from 'react';
import { Banknote } from 'lucide-react';
import { Button, Input, Select, Sheet, useToast } from '@/components/ui';
import { FormAlert, MoneyInput, useApiForm } from '@/components/form';
import { useI18n } from '@/lib/i18n';
import { methodLabel, reasonText, useMoney } from '@/lib/counter';
import { OpenShiftSheet } from '@/components/counter/ShiftBits';
import { PAYMENT_METHODS, type PaymentRow } from '@/types/counter';

interface Props {
    open: boolean;
    onClose: () => void;
    invoice: { id: string; invoice_no: string; balance: string };
    onPaid: (payment: PaymentRow) => void;
}

/** Take a payment against an invoice. Cash needs the cashier's open shift: the sheet offers to open one right there. */
export function PaySheet({ open, onClose, invoice, onPaid }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const money = useMoney();
    const form = useApiForm({ method: 'cash', amount: invoice.balance, reference: '' });
    const [shiftOpen, setShiftOpen] = useState(false);

    useEffect(() => {
        if (open) form.setData({ method: 'cash', amount: invoice.balance, reference: '' });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, invoice.id, invoice.balance]);

    const save = async () => {
        try {
            const res = await form.submit<{ message: string; data: { payment: PaymentRow } }>('POST', `/lab/invoices/${invoice.id}/payments`, { reference: form.data.reference || null });
            toast.success(t('cn.pay.recorded'));
            onPaid(res.data.payment);
            onClose();
        } catch {
            /* shown in the form */
        }
    };

    return (
        <>
            <Sheet
                open={open && !shiftOpen}
                onClose={onClose}
                placement="center"
                title={t('cn.pay.title', { no: invoice.invoice_no })}
                description={t('cn.pay.due', { amount: money(invoice.balance) })}
                footer={
                    <>
                        <Button onClick={onClose}>{t('common.cancel')}</Button>
                        <Button variant="primary" loading={form.processing} icon={<Banknote className="size-4" aria-hidden />} onClick={() => void save()}>
                            {t('cn.pay.take')}
                        </Button>
                    </>
                }
            >
                <form onSubmit={(e) => { e.preventDefault(); void save(); }} className="flex flex-col gap-4">
                    <FormAlert message={form.formError ? reasonText(form.reason, form.formError) : null} />
                    {form.reason === 'shift_required' ? (
                        <Button onClick={() => setShiftOpen(true)}>{t('cn.shift.open')}</Button>
                    ) : null}
                    <Select label={t('cn.pay.method')} value={form.data.method} onChange={(e) => form.set('method', e.target.value)} options={PAYMENT_METHODS.map((m) => ({ value: m, label: methodLabel(m) }))} error={form.errors.method} />
                    <MoneyInput label={t('cn.pay.amount')} value={form.data.amount} onChange={(v) => form.set('amount', v)} error={form.errors.amount} data-autofocus />
                    {form.data.method !== 'cash' ? <Input label={t('cn.pay.reference')} value={form.data.reference} onChange={(e) => form.set('reference', e.target.value)} error={form.errors.reference} /> : null}
                    <button type="submit" className="hidden" tabIndex={-1} aria-hidden />
                </form>
            </Sheet>
            <OpenShiftSheet open={shiftOpen} onClose={() => setShiftOpen(false)} onOpened={() => { setShiftOpen(false); form.clearErrors(); }} />
        </>
    );
}
