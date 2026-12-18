import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { ArrowDownToLine, ArrowUpFromLine, Banknote, Landmark, Smartphone } from 'lucide-react';
import { AsyncSelect, DateField, FormAlert, MoneyInput, type AsyncOption } from '@/components/form';
import { Button, Input, Select, Sheet, Textarea, useToast } from '@/components/ui';
import { ChoiceGroup, type Choice } from '@/components/finance/ChoiceGroup';
import { FIN, ROLE_LABELS, partyLoader, type EntryBody, type FinanceEntry, type FinanceKind, type FinanceOptions, type FormKey, type MoneyMethod, type Plan } from '@/lib/finance';
import { api, http, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { cn } from '@/lib/cn';

const TITLE: Record<FormKey, MessageKey> = { expense: 'fin.expense.title', income: 'fin.income.title', supplier: 'fin.supplier.title', client: 'fin.client.title', drawer: 'fin.drawer.title', bank: 'fin.bank.title' };
const DESC: Record<FormKey, MessageKey> = { expense: 'fin.expense.desc', income: 'fin.income.desc', supplier: 'fin.supplier.desc', client: 'fin.client.desc', drawer: 'fin.drawer.desc', bank: 'fin.bank.desc' };

const num = (v: string): number => Number(v.replace(/,/g, '')) || 0;
const fmt = (v: string | number): string => new Intl.NumberFormat('en-GB', { maximumFractionDigits: 2 }).format(Number(v));

/** One plain sentence per effect: "Cash in hand decreases 5,000". Decreases first, as people read money leaving before money arriving. */
export function describePlan(plan: Plan, t: (k: MessageKey, v?: Record<string, string | number>) => string, locale: string): string {
    const label = (l: Plan['lines'][number]): string => (l.role !== null && ROLE_LABELS.has(l.role) ? t(`fin.role.${l.role}` as MessageKey) : locale === 'ur' && l.account_ur ? l.account_ur : l.account);
    const ordered = [...plan.lines].sort((a, b) => Number(b.effect === 'decrease') - Number(a.effect === 'decrease'));
    return ordered.map((l) => t(l.effect === 'increase' ? 'fin.effect.increase' : 'fin.effect.decrease', { account: label(l), amount: fmt(l.amount) })).join('; ');
}

interface Props {
    form: FormKey;
    options: FinanceOptions;
    branchId: string;
    onClose: () => void;
    onSaved: (entry: FinanceEntry) => void;
}

/** The six plain forms. No account is ever picked: the server maps what happened to the books and the preview line says what will change. */
export function MoneyForm({ form, options, branchId, onClose, onSaved }: Props) {
    const { t, locale } = useI18n();
    const toast = useToast();
    const amountRef = useRef<HTMLInputElement>(null);
    const [amount, setAmount] = useState('');
    const [date, setDate] = useState(options.today);
    const [method, setMethod] = useState<MoneyMethod>('cash');
    const [bankId, setBankId] = useState(options.banks[0]?.id ?? '');
    const [category, setCategory] = useState<string>('');
    const [way, setWay] = useState<'in' | 'out'>(form === 'bank' ? 'out' : 'in');
    const [party, setParty] = useState<AsyncOption | null>(null);
    const [note, setNote] = useState('');
    const [reference, setReference] = useState('');
    const [file, setFile] = useState<File | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
    const [plan, setPlan] = useState<Plan | null>(null);
    const [planError, setPlanError] = useState<string | null>(null);
    const [checking, setChecking] = useState(false);

    const kind: FinanceKind = form === 'drawer' ? (way === 'in' ? 'drawer_topup' : 'drawer_withdrawal')
        : form === 'bank' ? (way === 'out' ? 'cash_to_bank' : 'bank_to_cash')
        : form === 'supplier' ? 'supplier_payment' : form === 'client' ? 'client_receipt' : form;
    const effectiveMethod: MoneyMethod = form === 'drawer' ? 'cash' : form === 'bank' ? (way === 'out' ? 'cash' : 'bank') : method;
    const usesBank = (form === 'bank') || (effectiveMethod === 'bank' && form !== 'client');
    const categories = form === 'income' ? options.income_categories : options.expense_categories;
    const needsCategory = form === 'expense' || form === 'income';

    const body = useMemo<EntryBody>(() => ({
        kind, category: needsCategory ? category || null : null, amount, entry_date: form === 'client' ? undefined : date, method: effectiveMethod,
        bank_account_id: usesBank ? bankId || null : null, supplier_id: form === 'supplier' ? party?.value ?? null : null,
        corporate_client_id: form === 'client' ? party?.value ?? null : null, reference: reference || null, note: note || null,
    }), [kind, category, needsCategory, amount, date, form, effectiveMethod, usesBank, bankId, party, reference, note]);

    // live one-line preview ("Cash in hand decreases 5,000; Electricity expense increases 5,000"); nothing is written
    const ready = num(amount) > 0 && (!needsCategory || category !== '') && (form !== 'supplier' && form !== 'client' || party !== null) && (!usesBank || bankId !== '');
    useEffect(() => {
        if (!ready) {
            setPlan(null);
            setPlanError(null);
            return;
        }
        const ac = new AbortController();
        setChecking(true);
        const id = window.setTimeout(() => {
            api.post<{ data: Plan }>(`${FIN}/preview`, { ...body, branch_id: branchId }, ac.signal)
                .then((r) => { setPlan(r.data); setPlanError(null); })
                .catch((e: unknown) => {
                    if (e instanceof DOMException && e.name === 'AbortError') return;
                    setPlan(null);
                    setPlanError(e instanceof HttpError ? e.message : t('fin.loadError'));
                })
                .finally(() => setChecking(false));
        }, 250);
        return () => { window.clearTimeout(id); ac.abort(); };
    }, [ready, body, branchId, t]);

    useEffect(() => { amountRef.current?.focus(); }, []);

    const submit = (e: FormEvent): void => {
        e.preventDefault();
        if (busy) return;
        setBusy(true);
        setError(null);
        setFieldErrors({});
        http<{ data: FinanceEntry }>('POST', `${FIN}/entries`, { body: { ...body, branch_id: branchId } })
            .then(async (r) => {
                if (file) {
                    const fd = new FormData();
                    fd.append('file', file);
                    await http('POST', `${FIN}/entries/${r.data.id}/attachment`, { body: fd }).catch((err: unknown) => {
                        toast.warning(err instanceof HttpError ? err.message : t('fin.loadError'));
                    });
                }
                toast.success(t(r.data.status === 'pending' ? 'fin.sent' : 'fin.saved', { no: r.data.entry_no }));
                onSaved(r.data);
            })
            .catch((err: unknown) => {
                if (err instanceof HttpError) {
                    if (err.status === 422 && Object.keys(err.errors).length) setFieldErrors(err.firstErrors);
                    else setError(err.message);
                } else setError(t('fin.loadError'));
            })
            .finally(() => setBusy(false));
    };

    const methodChoices: Array<Choice<MoneyMethod>> = [
        { value: 'cash', label: t('fin.from.cash'), icon: <Banknote className="size-5" /> },
        { value: 'bank', label: t('fin.from.bank'), icon: <Landmark className="size-5" /> },
        { value: 'wallet', label: t('fin.from.wallet'), icon: <Smartphone className="size-5" /> },
    ];

    return (
        <Sheet open onClose={onClose} placement="center" title={t(TITLE[form])} description={t(DESC[form])}
            footer={<><Button onClick={onClose}>{t('fin.cancel')}</Button><Button variant="primary" size="lg" type="submit" form="money-form" loading={busy} disabled={!ready || planError !== null}>{plan?.needs_approval ? t('fin.saveApproval') : t('fin.save')}</Button></>}>
            <form id="money-form" noValidate onSubmit={submit} className="flex flex-col gap-5" data-testid={`form-${form}`}>
                <FormAlert message={error} />

                {form === 'drawer' ? (
                    <ChoiceGroup<'in' | 'out'> label={t('fin.f.whichWay')} value={way} onChange={setWay} columns={2}
                        choices={[{ value: 'in', label: t('fin.drawer.topup'), icon: <ArrowDownToLine className="size-5" /> }, { value: 'out', label: t('fin.drawer.withdraw'), icon: <ArrowUpFromLine className="size-5" /> }]} />
                ) : null}
                {form === 'bank' ? (
                    <ChoiceGroup<'in' | 'out'> label={t('fin.f.whichWay')} value={way} onChange={setWay} columns={2}
                        choices={[{ value: 'out', label: t('fin.bank.deposit'), icon: <ArrowUpFromLine className="size-5" /> }, { value: 'in', label: t('fin.bank.withdraw'), icon: <ArrowDownToLine className="size-5" /> }]} />
                ) : null}

                {needsCategory ? (
                    <ChoiceGroup<string> label={t('fin.f.category')} required value={category} onChange={setCategory} error={fieldErrors.category}
                        choices={categories.map((c) => ({ value: c, label: t(`fin.cat.${c}` as MessageKey) }))} />
                ) : null}

                {form === 'supplier' ? <AsyncSelect label={t('fin.f.supplier')} required loader={partyLoader('supplier')} value={party} onChange={setParty} minChars={0} error={fieldErrors.supplier_id} placeholder={t('fin.f.searchMore')} /> : null}
                {form === 'client' ? <AsyncSelect label={t('fin.f.client')} required loader={partyLoader('corporate')} value={party} onChange={setParty} minChars={0} error={fieldErrors.corporate_client_id} placeholder={t('fin.f.searchMore')} hint={t('fin.clientHint')} /> : null}

                <MoneyInput ref={amountRef} label={t('fin.f.amount')} required value={amount} onChange={setAmount} error={fieldErrors.amount} className="h-14 text-2xl font-semibold" data-testid="amount" data-autofocus />

                {form === 'expense' || form === 'income' || form === 'supplier' || form === 'client' ? (
                    <ChoiceGroup<MoneyMethod> label={t(form === 'expense' || form === 'supplier' ? 'fin.f.paidFrom' : 'fin.f.receivedInto')} required value={method} onChange={setMethod} choices={methodChoices} error={fieldErrors.method} />
                ) : null}

                {usesBank ? (
                    <Select label={t('fin.f.bankAccount')} hint={form === 'bank' ? undefined : t('fin.f.bankAccountHint')} value={bankId} error={fieldErrors.bank_account_id} onChange={(e) => setBankId(e.target.value)}
                        options={[...(form === 'bank' ? [] : [{ value: '', label: t('fin.from.bank') }]), ...options.banks.map((b) => ({ value: b.id, label: b.account_no ? `${b.name} (${b.account_no})` : b.name }))]} />
                ) : null}

                {form === 'client' ? (
                    <p className="text-[13px] text-ink-3">{t('fin.clientToday')}{method === 'cash' ? ` ${t('fin.clientCashShift')}` : ''}</p>
                ) : (
                    <DateField label={t('fin.f.date')} hint={t('fin.f.dateHint')} value={date} max={options.today} onChange={setDate} error={fieldErrors.entry_date} />
                )}

                <Textarea label={t('fin.f.note')} hint={t('fin.f.noteHint')} rows={2} value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} error={fieldErrors.note} />
                {form === 'supplier' || form === 'client' ? <Input label={t('fin.f.reference')} value={reference} maxLength={100} onChange={(e) => setReference(e.target.value)} /> : null}
                {form === 'expense' || form === 'income' || form === 'supplier' ? (
                    <Input type="file" label={t('fin.f.attach')} hint={t('fin.f.attachHint')} accept="image/jpeg,image/png,application/pdf" onChange={(e) => setFile(e.target.files?.[0] ?? null)} data-testid="attachment" />
                ) : null}

                <section aria-live="polite" className={cn('rounded-2xl p-4 text-[15px]', planError ? 'bg-danger-soft text-danger' : 'bg-[var(--hover)] text-ink')} data-testid="preview">
                    <p className="mb-1 text-[12px] font-semibold tracking-wide text-ink-3 uppercase">{t('fin.preview.title')}</p>
                    {planError ? <p role="alert">{planError}</p>
                        : plan ? (
                            <>
                                <p data-testid="preview-line" className="leading-relaxed">{describePlan(plan, t, locale)}</p>
                                {plan.allocations.length > 0 ? <ul className="mt-1 list-disc ps-5 text-[13px] text-ink-2">{plan.allocations.map((a) => <li key={a.invoice_id}>{t('fin.preview.pays', { no: a.invoice_no, amount: fmt(a.amount) })}</li>)}</ul> : null}
                                {plan.needs_approval ? <p className="mt-2 font-medium text-warning" data-testid="needs-approval">{t('fin.overLimit', { limit: fmt(plan.threshold ?? 0) })}</p> : null}
                            </>
                        ) : <p className="text-ink-3">{checking ? t('fin.preview.loading') : t('fin.preview.empty')}</p>}
                </section>
            </form>
        </Sheet>
    );
}
