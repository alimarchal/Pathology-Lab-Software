import { useState } from 'react';
import { router } from '@inertiajs/react';
import { HandCoins } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { AsyncSelect, DateField, FormAlert, referrerLoader, useApiForm, type AsyncOption } from '@/components/form';
import { MoneyTabs } from '@/components/finance/bits';
import { Badge, Button, Input, Select, Sheet, useToast } from '@/components/ui';
import { api, HttpError } from '@/lib/http';
import { Can } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { formatDate, isoDate } from '@/lib/format';
import { methodLabel, reasonText, statusLabel, useMoney } from '@/lib/counter';
import { PAYMENT_METHODS, type CommissionRow } from '@/types/counter';
import type { Paginated } from '@/types/shared';

const ONLY = ['commissions', 'filters'];
const DEFAULTS = { sort: '-accrued_at' };

export default function Commissions({ commissions }: { commissions: Paginated<CommissionRow> }) {
    const { t } = useI18n();
    const money = useMoney();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const [run, setRun] = useState(false);
    const filters: FilterDef[] = [
        { key: 'referrer_id', type: 'async', label: t('cn.order.referrer'), loader: referrerLoader },
        { key: 'accrued', type: 'dateRange', label: t('cn.comm.accrued'), fromKey: 'from', toKey: 'to' },
        { key: 'status', type: 'select', label: t('cn.col.status'), options: ['accrued', 'approved', 'paid', 'cancelled'].map((s) => ({ value: s, label: statusLabel(s) })) },
        { key: 'unpaid', type: 'boolean', label: t('cn.comm.unpaid') },
    ];
    const columns: DataListColumn<CommissionRow>[] = [
        { key: 'referrer', header: t('cn.order.referrer'), required: true, card: 'title', cell: (c) => c.referrer_name ?? '', value: (c) => c.referrer_name ?? '' },
        { key: 'accrued', header: t('cn.comm.accrued'), sortKey: 'accrued_at', card: 'subtitle', cell: (c) => <span className="whitespace-nowrap">{formatDate(c.accrued_at, true)}</span>, value: (c) => formatDate(c.accrued_at, true) },
        { key: 'basis', header: t('cn.comm.basis'), align: 'end', show: 'xl', cell: (c) => money(c.basis_amount), value: (c) => c.basis_amount },
        { key: 'rate', header: t('cn.comm.rate'), align: 'end', show: 'xl', cell: (c) => (c.rate_type === 'percent' ? `${Number(c.rate)}%` : money(c.rate)), value: (c) => c.rate },
        { key: 'amount', header: t('cn.comm.amount'), sortKey: 'commission_amount', align: 'end', cell: (c) => money(c.commission_amount), value: (c) => c.commission_amount },
        { key: 'status', header: t('cn.col.status'), sortKey: 'status', card: 'badge', cell: (c) => <Badge tone={c.status === 'paid' ? 'success' : 'warning'}>{statusLabel(c.status)}</Badge>, value: (c) => statusLabel(c.status) },
    ];
    return (
        <AppLayout title={t('nav.i.commissions')} actions={<Can perm="commissions.pay"><Button variant="primary" icon={<HandCoins className="size-4" aria-hidden />} onClick={() => setRun(true)} data-testid="payout-run">{t('cn.comm.run')}</Button></Can>}>
            <MoneyTabs area="commissions" />
            <DataList<CommissionRow> id="commissions" title={t('cn.tab.commissions')} list={list} rows={commissions.data} meta={commissions} rowKey={(c) => c.id} quickKey="status" filters={filters} columns={columns} emptyTitle={t('cn.comm.empty')} />
            {run ? <PayoutSheet onClose={() => setRun(false)} onDone={() => router.reload()} /> : null}
        </AppLayout>
    );
}

interface Preview { count: number; total: string; rows: Array<{ id: string; commission_amount: string; description: string }> }

/** Payout run: pick referrer + period, preview what will be paid, then record the payout. */
function PayoutSheet({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const money = useMoney();
    const today = isoDate(new Date());
    const [referrer, setReferrer] = useState<AsyncOption | null>(null);
    const [from, setFrom] = useState(isoDate(new Date(Date.now() - 30 * 86400000)));
    const [to, setTo] = useState(today);
    const [preview, setPreview] = useState<Preview | null>(null);
    const [previewError, setPreviewError] = useState<string | null>(null);
    const form = useApiForm({ method: 'cash', reference: '', notes: '' });
    const doPreview = async () => {
        if (!referrer) return;
        setPreviewError(null);
        try {
            setPreview((await api.get<{ data: Preview }>('/lab/commissions/payout-preview', { referrer_id: referrer.value, from, to })).data);
        } catch (e) {
            setPreview(null);
            setPreviewError(e instanceof HttpError ? e.message : t('common.error'));
        }
    };
    const pay = async () => {
        if (!referrer) return;
        try {
            await form.submit('POST', '/lab/commissions/payouts', { referrer_id: referrer.value, from, to });
            toast.success(t('cn.comm.paid'));
            onDone();
            onClose();
        } catch {
            /* in form */
        }
    };
    return (
        <Sheet open onClose={onClose} title={t('cn.comm.run')} description={t('cn.comm.runDesc')} footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" disabled={!preview || preview.count === 0} loading={form.processing} onClick={() => void pay()}>{t('cn.comm.pay', { amount: preview ? money(preview.total) : '' })}</Button></>}>
            <div className="flex flex-col gap-4">
                <FormAlert message={form.formError ? reasonText(form.reason, form.formError) : previewError} />
                <AsyncSelect label={t('cn.order.referrer')} value={referrer} onChange={(o) => { setReferrer(o); setPreview(null); }} loader={referrerLoader} minChars={1} required />
                <div className="grid grid-cols-2 gap-3">
                    <DateField label={t('cn.coupon.from')} value={from} onChange={(v) => { setFrom(v); setPreview(null); }} />
                    <DateField label={t('cn.coupon.to')} value={to} onChange={(v) => { setTo(v); setPreview(null); }} />
                </div>
                <Button onClick={() => void doPreview()} disabled={!referrer}>{t('cn.comm.preview')}</Button>
                {preview ? (
                    <div className="rounded-xl bg-surface-2 p-4 text-[14px]" data-testid="payout-preview">
                        <p className="font-semibold">{t('cn.comm.previewTitle', { n: preview.count, amount: money(preview.total) })}</p>
                        <ul className="mt-2 flex max-h-40 flex-col gap-1 overflow-y-auto">
                            {preview.rows.slice(0, 20).map((r) => <li key={r.id} className="flex justify-between gap-2"><span className="min-w-0 truncate">{r.description}</span><span className="tabular-nums">{money(r.commission_amount)}</span></li>)}
                        </ul>
                    </div>
                ) : null}
                <Select label={t('cn.pay.method')} value={form.data.method} onChange={(e) => form.set('method', e.target.value)} options={PAYMENT_METHODS.map((m) => ({ value: m, label: methodLabel(m) }))} />
                <Input label={t('cn.pay.reference')} value={form.data.reference} onChange={(e) => form.set('reference', e.target.value)} />
                <Input label={t('cn.shift.notes')} value={form.data.notes} onChange={(e) => form.set('notes', e.target.value)} />
            </div>
        </Sheet>
    );
}
