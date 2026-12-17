import { useCallback, useMemo, useState } from 'react';
import { ArrowDownLeft, ArrowUpRight, Ban, HandCoins, Truck, UserRound } from 'lucide-react';
import { Amount, BanksTabs, BooksPage, StatusPill } from '@/components/books/kit';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { AsyncSelect, DateField, FormAlert, MoneyInput, useApiForm, useConfirm, type AsyncOption } from '@/components/form';
import { Badge, Button, Select, Sheet, Textarea, useToast, Input } from '@/components/ui';
import { ACC, today, useApi, useBooksCan, useBranches, useCurrentBranchId, type BankAccount, type Paged } from '@/lib/accounting';
import { partyLoaders } from '@/lib/accountingLoaders';
import type { AgeingData } from '@/lib/accountingReports';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Payment {
    id: string;
    branch_id: string;
    party_id: string;
    party: { type: string; name: string | null } | null;
    direction: 'pay' | 'receive';
    method: string;
    bank_account_id: string | null;
    amount: string;
    paid_on: string;
    reference: string | null;
    status: 'posted' | 'void';
    void_reason: string | null;
}

type Kind = 'supplier' | 'referrer' | 'customer';
const METHODS = ['cash', 'card', 'bank_transfer', 'cheque', 'wallet', 'online'] as const;

/** Money going out to suppliers and referrers, money coming in on account from customers. Each one posts to the books in the same transaction. */
export default function Payments() {
    const { t } = useI18n();
    const can = useBooksCan();
    const toast = useToast();
    const confirm = useConfirm();
    const branches = useBranches();
    const [form, setForm] = useState<Kind | null>(null);
    const defaults = useMemo(() => ({ sort: '-paid_on' }), []);
    const list = useFetchList<Payment>(`${ACC}/party-payments`, { defaults });

    const filters: FilterDef[] = [
        { key: 'reference', type: 'text', label: t('acc.col.reference') },
        { key: 'date', type: 'dateRange', label: t('acc.col.date'), fromKey: 'from', toKey: 'to' },
        { key: 'direction', type: 'select', label: t('acc.pay.direction'), options: [{ value: 'pay', label: t('acc.pay.paid') }, { value: 'receive', label: t('acc.pay.received') }] },
        { key: 'method', type: 'select', label: t('acc.pay.method'), options: METHODS.map((m) => ({ value: m, label: t(`acc.method.${m}` as MessageKey) })) },
        { key: 'status', type: 'select', label: t('acc.col.status'), options: [{ value: 'posted', label: t('acc.status.posted') }, { value: 'void', label: t('acc.status.void') }] },
        { key: 'branch_id', type: 'select', label: t('acc.col.branch'), options: branches.map((b) => ({ value: b.id, label: b.name })) },
    ];

    const voidPayment = useCallback(async (p: Payment): Promise<void> => {
        const r = await confirm({ title: t('acc.pay.voidTitle'), description: t('acc.pay.voidHint'), danger: true, confirmLabel: t('acc.pay.void'), reason: { required: true, label: t('acc.journal.reason') } });
        if (!r.confirmed) return;
        api.post(`${ACC}/party-payments/${p.id}/void`, { reason: r.reason })
            .then(() => { toast.success(t('acc.pay.voided')); list.reload(); })
            .catch((e: unknown) => toast.error(e instanceof HttpError ? e.message : t('common.error')));
    }, [confirm, t, toast, list]);

    const columns: DataListColumn<Payment>[] = [
        { key: 'date', header: t('acc.col.date'), sortKey: 'paid_on', required: true, card: 'subtitle', cell: (p) => formatDate(p.paid_on), value: (p) => formatDate(p.paid_on) },
        {
            key: 'party', header: t('acc.pay.party'), required: true, card: 'title', printWidth: 3,
            cell: (p) => <span className="inline-flex items-center gap-2">{p.direction === 'pay' ? <ArrowUpRight className="size-4 text-ink-3" aria-hidden /> : <ArrowDownLeft className="size-4 text-success" aria-hidden />}<span>{p.party?.name ?? '-'}</span><span className="text-[12px] text-ink-3">{p.party ? t(`acc.pay.type.${p.party.type}` as MessageKey) : ''}</span></span>,
            value: (p) => `${p.party?.name ?? ''}`,
        },
        { key: 'dir', header: t('acc.pay.direction'), show: 'lg', cell: (p) => <Badge tone={p.direction === 'pay' ? 'warning' : 'success'}>{p.direction === 'pay' ? t('acc.pay.paid') : t('acc.pay.received')}</Badge>, value: (p) => (p.direction === 'pay' ? t('acc.pay.paid') : t('acc.pay.received')) },
        { key: 'method', header: t('acc.pay.method'), show: 'lg', cell: (p) => t(`acc.method.${p.method}` as MessageKey), value: (p) => t(`acc.method.${p.method}` as MessageKey) },
        { key: 'branch', header: t('acc.col.branch'), show: 'xl', cell: (p) => branches.find((b) => b.id === p.branch_id)?.name ?? '', value: (p) => branches.find((b) => b.id === p.branch_id)?.name ?? '' },
        { key: 'ref', header: t('acc.col.reference'), show: 'xl', cell: (p) => <span className="ltr-iso">{p.reference ?? ''}</span>, value: (p) => p.reference ?? '' },
        { key: 'amount', header: t('acc.col.amount'), sortKey: 'amount', align: 'end', cell: (p) => <Amount value={p.amount} />, value: (p) => p.amount },
        {
            key: 'status', header: t('acc.col.status'), card: 'badge', cell: (p) => (
                <span className="inline-flex items-center gap-2"><StatusPill status={p.status} />{p.status === 'posted' && can.payments_create ? <button type="button" className="rounded-md px-1.5 py-0.5 text-[12px] text-danger hover:bg-danger-soft" onClick={(e) => { e.stopPropagation(); void voidPayment(p); }} aria-label={t('acc.pay.voidFor', { name: p.party?.name ?? '' })}><Ban className="inline size-3.5" aria-hidden /> {t('acc.pay.void')}</button> : null}</span>
            ), value: (p) => t(`acc.status.${p.status}` as MessageKey),
        },
    ];

    return (
        <BooksPage
            title={t('acc.pay.title')}
            subtitle={t('acc.pay.intro')}
            crumbs={[{ label: t('acc.nav.banks'), href: '/books/banks' }, { label: t('acc.pay.title') }]}
            actions={can.payments_create ? (
                <>
                    <Button variant="primary" icon={<Truck className="size-4" aria-hidden />} onClick={() => setForm('supplier')} data-testid="pay-supplier">{t('acc.pay.paySupplier')}</Button>
                    <Button icon={<HandCoins className="size-4" aria-hidden />} onClick={() => setForm('referrer')} data-testid="pay-referrer">{t('acc.pay.payReferrer')}</Button>
                    <Button icon={<UserRound className="size-4" aria-hidden />} onClick={() => setForm('customer')} data-testid="receive-customer">{t('acc.pay.receive')}</Button>
                </>
            ) : null}
        >
            <BanksTabs />
            <DataList<Payment>
                id="acc-payments"
                title={t('acc.pay.title')}
                list={list}
                rows={list.rows}
                meta={list.meta}
                error={list.error?.message ?? null}
                rowKey={(p) => p.id}
                searchKey="reference"
                searchPlaceholder={t('acc.pay.search')}
                filters={filters}
                columns={columns}
                emptyTitle={t('acc.pay.emptyTitle')}
                emptyDescription={t('acc.pay.emptyHint')}
            />
            {form ? <PaymentSheet kind={form} onClose={() => setForm(null)} onSaved={() => { setForm(null); list.reload(); }} /> : null}
        </BooksPage>
    );
}

function PaymentSheet({ kind, onClose, onSaved }: { kind: Kind; onClose: () => void; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const branches = useBranches();
    const current = useCurrentBranchId();
    const banks = useApi<Paged<BankAccount>>(`${ACC}/bank-accounts`, { 'filter[is_active]': 1, per_page: 100 });
    const [customerType, setCustomerType] = useState<'patient' | 'corporate'>('patient');
    const partyType = kind === 'customer' ? customerType : kind;
    const [party, setParty] = useState<AsyncOption | null>(null);
    const f = useApiForm({ branch_id: current ?? branches[0]?.id ?? '', method: 'cash', bank_account_id: '', amount: '', paid_on: today(), reference: '', notes: '' });
    const ageing = useApi<AgeingData>(kind === 'supplier' ? `${ACC}/reports/ageing-payables` : null, { as_of: today(), detail: 1, branch_id: 'all' });
    const open = ageing.data?.parties.find((p) => party && p.name === party.label);
    const needsBank = ['bank_transfer', 'cheque', 'online', 'card'].includes(f.data.method);
    const bankOptions = (banks.data?.data ?? []).filter((b) => b.kind !== 'cash' || f.data.method === 'cash');

    const save = (): void => {
        if (!party) return;
        f.submit<unknown>('POST', `${ACC}/party-payments`, {
            party_type: partyType, entity_id: party.value, direction: kind === 'customer' ? 'receive' : 'pay',
            bank_account_id: f.data.bank_account_id || null, reference: f.data.reference || null, notes: f.data.notes || null,
        }).then(() => { toast.success(kind === 'customer' ? t('acc.pay.receivedDone') : t('acc.pay.paidDone')); onSaved(); }).catch(() => undefined);
    };
    const title = kind === 'supplier' ? t('acc.pay.paySupplier') : kind === 'referrer' ? t('acc.pay.payReferrer') : t('acc.pay.receive');
    const loader = partyLoaders[partyType as 'supplier' | 'referrer' | 'patient' | 'corporate'];

    return (
        <Sheet open onClose={onClose} title={title} description={t(`acc.pay.hint.${kind}` as MessageKey)}
            footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" type="submit" form="payment-form" loading={f.processing} disabled={!party}>{t('acc.pay.record')}</Button></>}>
            <form id="payment-form" noValidate onSubmit={(e) => { e.preventDefault(); save(); }} className="flex flex-col gap-4">
                <FormAlert message={f.formError} />
                {kind === 'customer' ? <Select label={t('acc.pay.customerType')} value={customerType} onChange={(e) => { setCustomerType(e.target.value as 'patient' | 'corporate'); setParty(null); }} options={[{ value: 'patient', label: t('acc.pay.type.patient') }, { value: 'corporate', label: t('acc.pay.type.corporate') }]} /> : null}
                <AsyncSelect key={partyType} label={t(`acc.pay.type.${partyType}` as MessageKey)} required loader={loader} value={party} onChange={setParty} error={f.errors.entity_id} minChars={1} />
                {kind === 'supplier' && party ? (
                    <div className="rounded-xl bg-[var(--hover)] p-3 text-[13px]" data-testid="allocation-preview">
                        <p className="font-medium text-ink">{t('acc.pay.openReceipts')}</p>
                        {open && open.documents?.length ? (
                            <ul className="mt-1 divide-y divide-line">{open.documents.map((d) => <li key={d.id} className="flex justify-between gap-3 py-1"><span><bdi dir="ltr">{d.number}</bdi>{d.due_date ? ` · ${formatDate(d.due_date)}` : ''}</span><Amount value={d.open} /></li>)}</ul>
                        ) : <p className="mt-1 text-ink-3">{ageing.loading ? t('common.loading') : t('acc.pay.noOpenReceipts')}</p>}
                        <p className="mt-2 text-ink-3">{t('acc.pay.fifo')}</p>
                    </div>
                ) : null}
                <Select label={t('acc.col.branch')} required value={f.data.branch_id} error={f.errors.branch_id} onChange={(e) => f.set('branch_id', e.target.value)} options={branches.map((b) => ({ value: b.id, label: b.name }))} />
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <MoneyInput label={t('acc.col.amount')} required value={f.data.amount} error={f.errors.amount} onChange={(v) => f.set('amount', v)} />
                    <DateField label={t('acc.pay.paidOn')} required value={f.data.paid_on} error={f.errors.paid_on} onChange={(v) => f.set('paid_on', v)} />
                </div>
                <Select label={t('acc.pay.method')} value={f.data.method} onChange={(e) => f.set('method', e.target.value)} options={METHODS.map((m) => ({ value: m, label: t(`acc.method.${m}` as MessageKey) }))} />
                <Select label={t('acc.pay.bank')} required={needsBank} hint={needsBank ? t('acc.pay.bankHint') : t('acc.pay.bankOptional')} value={f.data.bank_account_id} error={f.errors.bank_account_id} onChange={(e) => f.set('bank_account_id', e.target.value)} options={[{ value: '', label: needsBank ? t('acc.pay.pickBank') : t('acc.pay.defaultBank') }, ...bankOptions.map((b) => ({ value: b.id, label: b.name }))]} />
                <Input label={t('acc.col.reference')} hint={t('acc.pay.refHint')} value={f.data.reference} error={f.errors.reference} onChange={(e) => f.set('reference', e.target.value)} maxLength={100} />
                <Textarea label={t('acc.pay.notes')} rows={2} value={f.data.notes} onChange={(e) => f.set('notes', e.target.value)} maxLength={500} />
            </form>
        </Sheet>
    );
}
