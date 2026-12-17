import { useEffect, useMemo, useState } from 'react';
import { CheckCircle2, Landmark, Pencil, Plus, Scale } from 'lucide-react';
import { Amount, BanksTabs, BooksPage, ErrorBox, SkeletonBlock } from '@/components/books/kit';
import { AsyncSelect, DateField, FormAlert, MoneyInput, useApiForm, type AsyncOption } from '@/components/form';
import { Badge, Button, Card, Checkbox, EmptyState, Input, Select, Sheet, useToast } from '@/components/ui';
import { ACC, cents, fromCents, today, useApi, useBooksCan, useBranches, type BankAccount, type Paged } from '@/lib/accounting';
import { accountLoader } from '@/lib/accountingLoaders';
import type { StatementData, TrialBalanceData } from '@/lib/accountingReports';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { cn } from '@/lib/cn';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Unrec { id: string; entry_date: string; voucher_number: string | null; description: string | null; entry_description: string | null; debit: string; credit: string; branch_id: string | null }
interface Recon { id: string; statement_date: string; statement_balance: string; book_balance: string; status: string; completed_at: string | null }

const KINDS = ['bank', 'cash', 'card_clearing', 'wallet'] as const;

/** Cash drawers, bank accounts, clearing accounts: balances from the ledger and a basic statement reconciliation. */
export default function Banks() {
    const { t } = useI18n();
    const can = useBooksCan();
    const branches = useBranches();
    const list = useApi<Paged<BankAccount>>(`${ACC}/bank-accounts`, { per_page: 100, sort: 'name' });
    const tb = useApi<TrialBalanceData>(can.reports ? `${ACC}/reports/trial-balance` : null, { from: '2000-01-01', to: today(), branch_id: 'all', include_zero: 1 });
    const [edit, setEdit] = useState<BankAccount | 'new' | null>(null);
    const [recon, setRecon] = useState<BankAccount | null>(null);
    const bal = useMemo(() => new Map((tb.data?.rows ?? []).map((r) => [r.account_id, cents(r.closing_debit) - cents(r.closing_credit)])), [tb.data]);

    return (
        <BooksPage
            title={t('acc.nav.banks')}
            subtitle={t('acc.banks.intro')}
            crumbs={[{ label: t('acc.nav.banks') }]}
            actions={can.banks_manage ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setEdit('new')} data-testid="add-bank">{t('acc.banks.add')}</Button> : null}
        >
            <BanksTabs />
            {list.error ? <ErrorBox error={list.error} onRetry={list.reload} /> : !list.data ? <Card><SkeletonBlock rows={5} /></Card> : list.data.data.length === 0 ? (
                <Card><EmptyState icon={Landmark} title={t('acc.banks.emptyTitle')} description={t('acc.banks.emptyHint')} /></Card>
            ) : (
                <Card>
                    <div className="relative overflow-x-auto">
                        <table className="w-full min-w-[640px] text-[14px]" data-testid="banks-table">
                            <caption className="sr-only">{t('acc.banks.accounts')}</caption>
                            <thead>
                                <tr className="border-b border-line text-[12px] tracking-wide text-ink-3 uppercase">
                                    <th scope="col" className="px-5 py-3 text-start font-semibold">{t('acc.col.name')}</th>
                                    <th scope="col" className="px-3 py-3 text-start font-semibold">{t('acc.banks.kind')}</th>
                                    <th scope="col" className="px-3 py-3 text-start font-semibold max-lg:hidden">{t('acc.banks.ledgerAccount')}</th>
                                    <th scope="col" className="px-3 py-3 text-start font-semibold max-xl:hidden">{t('acc.col.branch')}</th>
                                    <th scope="col" className="px-3 py-3 text-end font-semibold">{t('acc.col.balance')}</th>
                                    <th scope="col" className="px-5 py-3 text-end font-semibold"><span className="sr-only">{t('acc.col.actions')}</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                {list.data.data.map((b) => (
                                    <tr key={b.id} className={cn('border-b border-line last:border-0', !b.is_active && 'text-ink-3')}>
                                        <td className="px-5 py-3">
                                            <span className="font-medium text-ink">{b.name}</span>
                                            {b.is_default ? <Badge tone="accent">{t('acc.banks.default')}</Badge> : null}
                                            {!b.is_active ? <Badge>{t('acc.status.inactive')}</Badge> : null}
                                            {b.bank_name || b.account_no_masked ? <span className="block text-[12px] text-ink-3"><bdi>{b.bank_name}</bdi> <bdi dir="ltr">{b.account_no_masked}</bdi></span> : null}
                                        </td>
                                        <td className="px-3 py-3">{t(`acc.banks.kind.${b.kind}` as MessageKey)}</td>
                                        <td className="px-3 py-3 max-lg:hidden">{b.account ? <><bdi dir="ltr" className="font-mono text-[13px] text-ink-3">{b.account.code}</bdi> {b.account.name}</> : null}</td>
                                        <td className="px-3 py-3 max-xl:hidden">{b.branch_id ? (branches.find((x) => x.id === b.branch_id)?.name ?? '') : t('acc.chart.allBranches')}</td>
                                        <td className="px-3 py-3 text-end">{b.account && tb.data ? <Amount value={fromCents(bal.get(b.account.id) ?? 0)} brackets /> : null}</td>
                                        <td className="px-5 py-3 text-end">
                                            <div className="flex justify-end gap-1">
                                                {can.banks_manage && b.kind === 'bank' ? <Button size="sm" icon={<Scale className="size-4" aria-hidden />} onClick={() => setRecon(b)} data-testid={`reconcile-${b.id}`}>{t('acc.banks.reconcile')}</Button> : null}
                                                {can.banks_manage ? <Button size="sm" variant="ghost" aria-label={t('acc.chart.edit', { name: b.name })} icon={<Pencil className="size-4" aria-hidden />} onClick={() => setEdit(b)} /> : null}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </Card>
            )}
            {recon ? <Reconcile bank={recon} onClose={() => setRecon(null)} /> : null}
            {edit ? <BankSheet bank={edit === 'new' ? null : edit} onClose={() => setEdit(null)} onSaved={() => { setEdit(null); list.reload(); }} /> : null}
        </BooksPage>
    );
}

function Reconcile({ bank, onClose }: { bank: BankAccount; onClose: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const unrec = useApi<{ data: Unrec[] }>(`${ACC}/bank-accounts/${bank.id}/unreconciled`);
    const book = useApi<StatementData>(bank.account ? `${ACC}/reports/account-statement` : null, { account_id: bank.account?.id ?? '', from: '2000-01-01', to: today(), branch_id: 'all', per_page: 1 });
    const history = useApi<{ data: Recon[] }>(`${ACC}/bank-accounts/${bank.id}/reconciliations`);
    const [date, setDate] = useState(today());
    const [balance, setBalance] = useState('');
    const [notes, setNotes] = useState('');
    const [ticked, setTicked] = useState<Set<string>>(new Set());
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);

    const lines = unrec.data?.data ?? [];
    const eligible = lines.filter((l) => l.entry_date <= date);
    useEffect(() => setTicked((s) => new Set([...s].filter((id) => eligible.some((l) => l.id === id)))), [date, unrec.data]); // eslint-disable-line react-hooks/exhaustive-deps
    const net = (l: Unrec): number => cents(l.debit) - cents(l.credit);
    // what was already cleared in earlier reconciliations = book balance - everything still open
    const preCleared = book.data ? cents(book.data.closing_balance) - lines.reduce((s, l) => s + net(l), 0) : null;
    const tickedNet = lines.filter((l) => ticked.has(l.id)).reduce((s, l) => s + net(l), 0);
    const cleared = preCleared === null ? null : preCleared + tickedNet;
    const diff = cleared === null || balance === '' ? null : cents(balance) - cleared;
    const ready = diff === 0 && ticked.size > 0;

    const toggleAll = (on: boolean): void => setTicked(on ? new Set(eligible.map((l) => l.id)) : new Set());
    const submit = (): void => {
        setBusy(true);
        setProblem(null);
        api.post(`${ACC}/bank-accounts/${bank.id}/reconcile`, { statement_date: date, statement_balance: balance, line_ids: [...ticked], notes: notes || null })
            .then(() => { toast.success(t('acc.recon.done')); setTicked(new Set()); setBalance(''); unrec.reload(); history.reload(); book.reload(); })
            .catch((e: unknown) => setProblem(e instanceof HttpError ? e.message : t('common.error')))
            .finally(() => setBusy(false));
    };

    return (
        <Sheet open onClose={onClose} placement="center" wide title={t('acc.recon.title', { name: bank.name })} description={t('acc.recon.intro')}
            footer={<><Button onClick={onClose}>{t('common.close')}</Button><Button variant="primary" icon={<CheckCircle2 className="size-4" aria-hidden />} disabled={!ready} loading={busy} onClick={submit} data-testid="reconcile-submit">{t('acc.recon.submit')}</Button></>}>
            <div className="flex w-full flex-col gap-4" data-testid="recon-body">
                <FormAlert message={problem} />
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <DateField label={t('acc.recon.statementDate')} value={date} onChange={setDate} />
                    <MoneyInput label={t('acc.recon.statementBalance')} value={balance} onChange={setBalance} hint={t('acc.recon.balanceHint')} />
                    <Input label={t('acc.recon.notes')} value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={500} />
                </div>
                <div className="grid grid-cols-3 gap-3 rounded-xl bg-[var(--hover)] p-4 text-[13px]" aria-live="polite" data-testid="recon-summary">
                    <div><p className="text-ink-3">{t('acc.recon.cleared')}</p><p className="text-[16px] font-semibold"><Amount value={cleared === null ? '' : fromCents(cleared)} brackets /></p></div>
                    <div><p className="text-ink-3">{t('acc.recon.statementBalance')}</p><p className="text-[16px] font-semibold"><Amount value={balance === '' ? '' : balance} brackets /></p></div>
                    <div><p className="text-ink-3">{t('acc.recon.difference')}</p><p className={cn('text-[16px] font-semibold', diff === 0 ? 'text-success' : diff === null ? 'text-ink-3' : 'text-danger')} data-testid="recon-diff">{diff === null ? '-' : <Amount value={fromCents(diff)} brackets />}</p></div>
                </div>
                {unrec.error ? <ErrorBox error={unrec.error} onRetry={unrec.reload} /> : !unrec.data ? <SkeletonBlock rows={4} /> : lines.length === 0 ? (
                    <p className="rounded-xl bg-[var(--hover)] px-4 py-6 text-center text-[14px] text-ink-3">{t('acc.recon.none')}</p>
                ) : (
                    <div className="max-h-[40vh] overflow-auto rounded-xl border border-line">
                        <table className="w-full text-[13.5px]">
                            <caption className="sr-only">{t('acc.recon.lines')}</caption>
                            <thead className="sticky top-0 bg-surface">
                                <tr className="border-b border-line text-[12px] tracking-wide text-ink-3 uppercase">
                                    <th scope="col" className="w-10 px-3 py-2"><input type="checkbox" aria-label={t('acc.recon.tickAll')} checked={eligible.length > 0 && ticked.size === eligible.length} onChange={(e) => toggleAll(e.target.checked)} className="size-4 accent-[var(--accent)]" /></th>
                                    <th scope="col" className="px-2 py-2 text-start font-semibold">{t('acc.col.date')}</th>
                                    <th scope="col" className="px-2 py-2 text-start font-semibold">{t('acc.col.voucher')}</th>
                                    <th scope="col" className="px-2 py-2 text-start font-semibold max-md:hidden">{t('acc.col.description')}</th>
                                    <th scope="col" className="px-2 py-2 text-end font-semibold">{t('acc.col.debit')}</th>
                                    <th scope="col" className="px-3 py-2 text-end font-semibold">{t('acc.col.credit')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {lines.map((l) => {
                                    const ok = l.entry_date <= date;
                                    return (
                                        <tr key={l.id} className={cn('border-b border-line last:border-0', !ok && 'text-ink-3')}>
                                            <td className="px-3 py-1.5"><input type="checkbox" disabled={!ok} aria-label={t('acc.recon.tick', { no: l.voucher_number ?? '' })} checked={ticked.has(l.id)} onChange={(e) => setTicked((s) => { const n = new Set(s); if (e.target.checked) n.add(l.id); else n.delete(l.id); return n; })} className="size-4 accent-[var(--accent)]" /></td>
                                            <td className="px-2 py-1.5">{formatDate(l.entry_date)}</td>
                                            <td className="px-2 py-1.5"><bdi dir="ltr">{l.voucher_number}</bdi></td>
                                            <td className="px-2 py-1.5 max-md:hidden">{l.description ?? l.entry_description}</td>
                                            <td className="px-2 py-1.5 text-end">{cents(l.debit) ? <Amount value={l.debit} /> : null}</td>
                                            <td className="px-3 py-1.5 text-end">{cents(l.credit) ? <Amount value={l.credit} /> : null}</td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
                {history.data && history.data.data.length ? (
                    <div>
                        <h3 className="mb-2 text-[13px] font-semibold tracking-wide text-ink-3 uppercase">{t('acc.recon.history')}</h3>
                        <ul className="divide-y divide-line rounded-xl border border-line text-[13.5px]">
                            {history.data.data.slice(0, 6).map((h) => (
                                <li key={h.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2"><span>{formatDate(h.statement_date)}</span><span className="text-ink-3">{t('acc.recon.book')}: <Amount value={h.book_balance} brackets /></span><Amount value={h.statement_balance} brackets strong /></li>
                            ))}
                        </ul>
                    </div>
                ) : null}
            </div>
        </Sheet>
    );
}

function BankSheet({ bank, onClose, onSaved }: { bank: BankAccount | null; onClose: () => void; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const branches = useBranches();
    const loader = useMemo(() => accountLoader({ type: 'ASSET' }), []);
    const [acc, setAcc] = useState<AsyncOption | null>(bank?.account ? { value: bank.account.id, label: `${bank.account.code}  ${bank.account.name}` } : null);
    const f = useApiForm({ kind: bank?.kind ?? 'bank', name: bank?.name ?? '', branch_id: bank?.branch_id ?? '', bank_name: bank?.bank_name ?? '', account_no: '', iban: '', is_default: bank?.is_default ?? false, is_active: bank?.is_active ?? true });
    const save = (): void => {
        const body: Record<string, unknown> = { name: f.data.name, branch_id: f.data.branch_id || null, bank_name: f.data.bank_name || null, is_default: f.data.is_default, is_active: f.data.is_active };
        if (f.data.account_no) body.account_no = f.data.account_no;
        if (f.data.iban) body.iban = f.data.iban;
        if (!bank) {
            body.kind = f.data.kind;
            body.account_id = acc?.value ?? '';
        }
        f.submit<unknown>(bank ? 'PATCH' : 'POST', bank ? `${ACC}/bank-accounts/${bank.id}` : `${ACC}/bank-accounts`, body).then(() => { toast.success(t('acc.banks.saved')); onSaved(); }).catch(() => undefined);
    };
    return (
        <Sheet open onClose={onClose} title={bank ? t('acc.banks.editTitle') : t('acc.banks.add')} description={t('acc.banks.sheetHint')}
            footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" type="submit" form="bank-form" loading={f.processing}>{t('common.save')}</Button></>}>
            <form id="bank-form" noValidate onSubmit={(e) => { e.preventDefault(); save(); }} className="flex flex-col gap-4">
                <FormAlert message={f.formError} />
                {!bank ? <Select label={t('acc.banks.kind')} value={f.data.kind} onChange={(e) => f.set('kind', e.target.value as BankAccount['kind'])} options={KINDS.map((k) => ({ value: k, label: t(`acc.banks.kind.${k}` as MessageKey) }))} /> : null}
                <Input label={t('acc.col.name')} required value={f.data.name} error={f.errors.name} onChange={(e) => f.set('name', e.target.value)} />
                {!bank ? <AsyncSelect label={t('acc.banks.ledgerAccount')} hint={t('acc.banks.ledgerHint')} required minChars={1} loader={loader} value={acc} onChange={setAcc} error={f.errors.account_id} /> : null}
                <Select label={t('acc.col.branch')} value={f.data.branch_id} onChange={(e) => f.set('branch_id', e.target.value)} options={[{ value: '', label: t('acc.chart.allBranches') }, ...branches.map((b) => ({ value: b.id, label: b.name }))]} />
                <Input label={t('acc.banks.bankName')} value={f.data.bank_name} onChange={(e) => f.set('bank_name', e.target.value)} />
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <Input label={t('acc.banks.accountNo')} hint={bank ? t('acc.banks.keepHint') : undefined} dir="ltr" value={f.data.account_no} onChange={(e) => f.set('account_no', e.target.value)} autoComplete="off" />
                    <Input label="IBAN" dir="ltr" value={f.data.iban} onChange={(e) => f.set('iban', e.target.value)} autoComplete="off" />
                </div>
                <Checkbox label={t('acc.banks.makeDefault')} checked={f.data.is_default} onChange={(e) => f.set('is_default', e.target.checked)} />
                {bank ? <Checkbox label={t('acc.status.active')} checked={f.data.is_active} onChange={(e) => f.set('is_active', e.target.checked)} /> : null}
            </form>
        </Sheet>
    );
}
