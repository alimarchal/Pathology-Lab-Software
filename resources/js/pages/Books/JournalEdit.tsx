import { useEffect, useMemo, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { CheckCircle2, Plus, Save, Scale, Send, Trash2, TriangleAlert } from 'lucide-react';
import { AccountCombo, type ComboHandle } from '@/components/books/AccountCombo';
import { Amount, BooksPage, ErrorBox, SkeletonBlock } from '@/components/books/kit';
import { DateField, FormAlert, sanitizeDecimal } from '@/components/form';
import { Button, Card, Checkbox, Input, Select, Textarea, useToast, SelectBox } from '@/components/ui';
import { ACC, BIG, cents, fmt, fromCents, MANUAL_VOUCHERS, today, useApi, useBooksCan, useCurrentBranchId, useBranches, type Account, type JournalEntry, type Paged } from '@/lib/accounting';
import { cn } from '@/lib/cn';
import { api, HttpError, http } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface LineDraft {
    key: number;
    account_id: string;
    description: string;
    debit: string;
    credit: string;
    branch_id: string;
    department_id: string;
}

let seq = 1;
const blank = (over: Partial<LineDraft> = {}): LineDraft => ({ key: seq++, account_id: '', description: '', debit: '', credit: '', branch_id: '', department_id: '', ...over });
const pad = (v: string): string => (v === '' ? '' : Number(v).toFixed(2));

/**
 * Manual journal entry. Keyboard: Tab through account > narration > debit > credit; Enter in the last cell adds a line pre-filled with the balancing
 * amount; Ctrl+S saves a draft; Ctrl+Enter posts. The entry cannot be saved while debits and credits differ (the server enforces it too).
 */
export default function JournalEdit({ entryId }: { entryId: string | null }) {
    const { t } = useI18n();
    const can = useBooksCan();
    const toast = useToast();
    const branches = useBranches();
    const current = useCurrentBranchId();
    const chart = useApi<Paged<Account>>(`${ACC}/accounts`, { 'filter[is_group]': 0, 'filter[is_active]': 1, per_page: BIG, sort: 'code', include: 'type' });
    const existing = useApi<{ data: JournalEntry }>(entryId ? `${ACC}/journal-entries/${entryId}` : null, { include: 'lines,lines.account' });
    const depts = useApi<{ data: Array<{ id: string; name: string }> }>('/admin/api/lookups/departments', { limit: 100 });

    const [head, setHead] = useState({ branch_id: current ?? branches[0]?.id ?? '', entry_date: today(), voucher_type: 'JV', reference: '', description: '' });
    const [lines, setLines] = useState<LineDraft[]>(() => [blank(), blank()]);
    const [dims, setDims] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [problem, setProblem] = useState<string | null>(null);
    const [busy, setBusy] = useState<'draft' | 'post' | null>(null);
    const [tried, setTried] = useState(false);
    const refs = useRef<Map<number, ComboHandle>>(new Map());
    const loaded = useRef(false);

    useEffect(() => {
        const e = existing.data?.data;
        if (!e || loaded.current) return;
        loaded.current = true;
        setHead({ branch_id: e.branch_id, entry_date: e.entry_date, voucher_type: e.voucher_type, reference: e.reference ?? '', description: e.description ?? '' });
        const ls = (e.lines ?? []).map((l) => blank({ account_id: l.account_id, description: l.description ?? '', debit: cents(l.debit) ? l.debit : '', credit: cents(l.credit) ? l.credit : '', branch_id: l.branch_id && l.branch_id !== e.branch_id ? l.branch_id : '', department_id: l.department_id ?? '' }));
        setLines(ls.length >= 2 ? ls : [...ls, blank()]);
        if (ls.some((l) => l.branch_id || l.department_id)) setDims(true);
    }, [existing.data]);

    const dr = lines.reduce((s, l) => s + cents(l.debit), 0);
    const cr = lines.reduce((s, l) => s + cents(l.credit), 0);
    const diff = dr - cr;
    const filled = lines.filter((l) => l.account_id || cents(l.debit) || cents(l.credit));
    const bothSides = lines.some((l) => cents(l.debit) > 0 && cents(l.credit) > 0);
    const missingAccount = filled.some((l) => !l.account_id);
    const balanced = dr > 0 && diff === 0;
    const complete = head.description.trim() !== '' && head.branch_id !== '' && filled.length >= 2 && !missingAccount && !bothSides;
    const canSave = balanced && complete;
    const problems: string[] = [];
    if (head.description.trim() === '') problems.push(t('acc.entry.needDescription'));
    if (filled.length < 2) problems.push(t('acc.entry.needTwoLines'));
    if (missingAccount) problems.push(t('acc.entry.needAccount'));
    if (bothSides) problems.push(t('acc.entry.oneSide'));
    if (!balanced && filled.length >= 1) problems.push(diff === 0 ? t('acc.entry.zero') : t('acc.entry.outOfBalance', { amount: fmt(fromCents(Math.abs(diff))) }));

    const upd = (key: number, patch: Partial<LineDraft>): void => setLines((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)));
    const setSide = (key: number, side: 'debit' | 'credit', raw: string): void => {
        const v = sanitizeDecimal(raw);
        upd(key, side === 'debit' ? { debit: v, ...(v ? { credit: '' } : {}) } : { credit: v, ...(v ? { debit: '' } : {}) });
    };
    const addLine = (): number => {
        const l = blank(diff > 0 ? { credit: fromCents(diff) } : diff < 0 ? { debit: fromCents(-diff) } : {});
        setLines((ls) => [...ls, l]);
        return l.key;
    };
    const focusLater = (key: number): void => {
        window.setTimeout(() => refs.current.get(key)?.focus(), 30);
    };
    const remove = (key: number): void => setLines((ls) => (ls.length > 2 ? ls.filter((l) => l.key !== key) : ls.map((l) => (l.key === key ? blank() : l))));

    const payload = (post: boolean): Record<string, unknown> => ({
        ...(entryId ? {} : { branch_id: head.branch_id }),
        entry_date: head.entry_date,
        voucher_type: head.voucher_type,
        reference: head.reference || null,
        description: head.description,
        post,
        lines: filled.map((l) => ({
            account_id: l.account_id,
            ...(cents(l.debit) ? { debit: l.debit } : { credit: l.credit }),
            ...(l.description ? { description: l.description } : {}),
            ...(l.branch_id ? { branch_id: l.branch_id } : {}),
            ...(l.department_id ? { department_id: l.department_id } : {}),
        })),
    });

    const save = (post: boolean): void => {
        setTried(true);
        setProblem(null);
        setErrors({});
        if (!canSave) return;
        setBusy(post ? 'post' : 'draft');
        const req = entryId ? http<{ data: JournalEntry }>('PUT', `${ACC}/journal-entries/${entryId}`, { body: payload(false) }) : api.post<{ data: JournalEntry }>(`${ACC}/journal-entries`, payload(post));
        req.then(async (r) => {
            if (entryId && post) await api.post(`${ACC}/journal-entries/${entryId}/post`);
            toast.success(post ? t('acc.journal.posted') : t('acc.entry.savedDraft'));
            router.visit(`/books/journal/${r.data.id}`);
        }).catch((e: unknown) => {
            if (e instanceof HttpError) {
                setErrors(e.firstErrors);
                setProblem(e.status === 422 ? t('acc.entry.fixErrors') : e.message);
            } else setProblem(t('common.error'));
            setBusy(null);
        });
    };

    useEffect(() => {
        const on = (ev: KeyboardEvent): void => {
            if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 's') { ev.preventDefault(); save(false); }
            else if ((ev.ctrlKey || ev.metaKey) && ev.key === 'Enter' && can.journal_post) { ev.preventDefault(); save(true); }
        };
        window.addEventListener('keydown', on);
        return () => window.removeEventListener('keydown', on);
    });

    const accounts = useMemo(() => chart.data?.data ?? [], [chart.data]);
    const crumbs = [{ label: t('acc.nav.journal'), href: '/books/journal' }, { label: entryId ? t('acc.journal.editTitle') : t('acc.journal.new') }];
    const title = entryId ? t('acc.journal.editTitle') : t('acc.journal.new');

    if (chart.error) return <BooksPage detail title={title} crumbs={crumbs}><ErrorBox error={chart.error} onRetry={chart.reload} /></BooksPage>;
    if (!chart.data || (entryId && !existing.data)) return <BooksPage detail title={title} crumbs={crumbs}>{existing.error ? <ErrorBox error={existing.error} onRetry={existing.reload} /> : <Card><SkeletonBlock rows={8} /></Card>}</BooksPage>;

    const rowError = (i: number, f: string): string | undefined => errors[`lines.${i}.${f}`];
    const num = 'h-9 w-full rounded-[10px] bg-surface px-3 text-end text-sm tabular-nums shadow-[0_0_0_1px_var(--border-strong)] transition focus:shadow-[0_0_0_1px_var(--accent),var(--ring)]';

    return (
        <BooksPage detail title={title} crumbs={crumbs} narrow>
            <form noValidate onSubmit={(e) => { e.preventDefault(); save(false); }} className="flex flex-col gap-5" data-testid="entry-form">
                <FormAlert message={problem} />
                <Card className="p-4 sm:p-6">
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <Select label={t('acc.col.branch')} required disabled={Boolean(entryId)} value={head.branch_id} error={errors.branch_id} onChange={(e) => setHead({ ...head, branch_id: e.target.value })} options={branches.map((b) => ({ value: b.id, label: b.name }))} />
                        <DateField label={t('acc.col.date')} required value={head.entry_date} error={errors.entry_date} onChange={(v) => setHead({ ...head, entry_date: v })} />
                        <Select label={t('acc.journal.voucherType')} value={head.voucher_type} onChange={(e) => setHead({ ...head, voucher_type: e.target.value })} options={MANUAL_VOUCHERS.map((v) => ({ value: v, label: `${v} - ${t(`acc.voucher.${v}` as MessageKey)}` }))} />
                        <Input label={t('acc.col.reference')} value={head.reference} error={errors.reference} onChange={(e) => setHead({ ...head, reference: e.target.value })} maxLength={100} />
                        <div className="sm:col-span-2 lg:col-span-4">
                            <Textarea label={t('acc.col.description')} rows={2} required value={head.description} error={errors.description ?? (tried && head.description.trim() === '' ? t('acc.entry.needDescription') : undefined)} onChange={(e) => setHead({ ...head, description: e.target.value })} maxLength={500} />
                        </div>
                    </div>
                </Card>

                <Card>
                    <div className="flex flex-wrap items-center justify-between gap-3 px-4 pt-4 pb-2 sm:px-6">
                        <h2 className="text-[15px] font-semibold text-ink">{t('acc.journal.lines')}</h2>
                        <Checkbox label={t('acc.entry.dims')} checked={dims} onChange={(e) => setDims(e.target.checked)} />
                    </div>
                    <div className="px-3 pb-2 sm:px-6">
                        <table className="w-full text-[14px] max-sm:block" data-testid="entry-grid">
                            <caption className="sr-only">{t('acc.journal.lines')}</caption>
                            <thead className="max-sm:hidden">
                                <tr className="text-xs tracking-wide text-ink-3">
                                    <th scope="col" className="w-8 py-2 pe-2 text-start font-medium">#</th>
                                    <th scope="col" className="min-w-[14rem] py-2 pe-2 text-start font-medium">{t('acc.col.account')}</th>
                                    <th scope="col" className="py-2 pe-2 text-start font-medium max-lg:hidden">{t('acc.entry.narration')}</th>
                                    {dims ? <th scope="col" className="py-2 pe-2 text-start font-medium max-xl:hidden">{t('acc.col.branch')}</th> : null}
                                    {dims ? <th scope="col" className="py-2 pe-2 text-start font-medium max-xl:hidden">{t('acc.col.department')}</th> : null}
                                    <th scope="col" className="w-36 py-2 pe-2 text-end font-medium">{t('acc.col.debit')}</th>
                                    <th scope="col" className="w-36 py-2 pe-2 text-end font-medium">{t('acc.col.credit')}</th>
                                    <th scope="col" className="w-10 py-2"><span className="sr-only">{t('acc.col.actions')}</span></th>
                                </tr>
                            </thead>
                            <tbody className="max-sm:block max-sm:divide-y max-sm:divide-line">
                                {lines.map((l, i) => (
                                    <tr key={l.key} className="align-top max-sm:grid max-sm:grid-cols-[1fr_1fr_2.25rem] max-sm:py-1.5" data-testid="entry-line">
                                        <td className="py-1.5 pe-2 pt-3 text-ink-3 max-sm:hidden">{i + 1}</td>
                                        <td className="py-1.5 pe-2 max-sm:col-span-3 max-sm:pe-0">
                                            <AccountCombo
                                                ref={(h) => { if (h) refs.current.set(l.key, h); else refs.current.delete(l.key); }}
                                                accounts={accounts}
                                                value={l.account_id}
                                                label={t('acc.entry.accountN', { n: i + 1 })}
                                                onChange={(id) => upd(l.key, { account_id: id })}
                                                error={rowError(i, 'account_id') ?? (tried && !l.account_id && (cents(l.debit) || cents(l.credit)) ? t('acc.entry.needAccount') : undefined)}
                                            />
                                        </td>
                                        <td className="py-1.5 pe-2 max-lg:hidden"><input aria-label={t('acc.entry.narrationN', { n: i + 1 })} value={l.description} onChange={(e) => upd(l.key, { description: e.target.value })} maxLength={255} className={cn(num, 'text-start')} /></td>
                                        {dims ? (
                                            <td className="py-1.5 pe-2 max-xl:hidden">
                                                <SelectBox aria-label={t('acc.entry.branchN', { n: i + 1 })} value={l.branch_id} onChange={(e) => upd(l.key, { branch_id: e.target.value })} className={cn(num, 'text-start')}>
                                                    <option value="">{t('acc.entry.sameBranch')}</option>
                                                    {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                                                </SelectBox>
                                            </td>
                                        ) : null}
                                        {dims ? (
                                            <td className="py-1.5 pe-2 max-xl:hidden">
                                                <SelectBox aria-label={t('acc.entry.deptN', { n: i + 1 })} value={l.department_id} onChange={(e) => upd(l.key, { department_id: e.target.value })} className={cn(num, 'text-start')}>
                                                    <option value="">-</option>
                                                    {(depts.data?.data ?? []).map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}
                                                </SelectBox>
                                            </td>
                                        ) : null}
                                        <td className="py-1.5 pe-2">
                                            <input aria-label={t('acc.entry.debitN', { n: i + 1 })} placeholder={t('acc.col.debit')} dir="ltr" inputMode="decimal" autoComplete="off" value={l.debit} onChange={(e) => setSide(l.key, 'debit', e.target.value)} onBlur={() => upd(l.key, { debit: pad(l.debit) })} className={cn(num, 'placeholder:text-ink-3 sm:placeholder:text-transparent')} />
                                        </td>
                                        <td className="py-1.5 pe-2">
                                            <input
                                                aria-label={t('acc.entry.creditN', { n: i + 1 })}
                                                placeholder={t('acc.col.credit')}
                                                dir="ltr"
                                                inputMode="decimal"
                                                autoComplete="off"
                                                value={l.credit}
                                                onChange={(e) => setSide(l.key, 'credit', e.target.value)}
                                                onBlur={() => upd(l.key, { credit: pad(l.credit) })}
                                                onKeyDown={(e) => {
                                                    if (e.key !== 'Enter') return;
                                                    e.preventDefault();
                                                    const next = lines[i + 1];
                                                    if (next) refs.current.get(next.key)?.focus();
                                                    else focusLater(addLine());
                                                }}
                                                className={cn(num, 'placeholder:text-ink-3 sm:placeholder:text-transparent')}
                                            />
                                        </td>
                                        <td className="py-1.5 text-end"><Button size="sm" variant="ghost" aria-label={t('acc.entry.removeLine', { n: i + 1 })} icon={<Trash2 className="size-4" aria-hidden />} onClick={() => remove(l.key)} /></td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot className="max-sm:block">
                                <tr className="border-t border-line font-semibold max-sm:grid max-sm:grid-cols-[1fr_1fr_2.25rem]">
                                    <td colSpan={2} className="py-3 pe-2 max-sm:hidden"><span className="sr-only">{t('acc.total')}</span></td>
                                    <td className="max-lg:hidden" />
                                    {dims ? <><td className="max-xl:hidden" /><td className="max-xl:hidden" /></> : null}
                                    <td className="py-3 pe-5 text-end" data-testid="total-debit"><Amount value={fromCents(dr)} /></td>
                                    <td className="py-3 pe-5 text-end" data-testid="total-credit"><Amount value={fromCents(cr)} /></td>
                                    <td />
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    <div className="flex flex-wrap items-center justify-between gap-3 border-t border-line px-4 py-3.5 sm:px-6">
                        <Button icon={<Plus className="size-4" aria-hidden />} onClick={() => focusLater(addLine())} data-testid="add-line">{t('acc.entry.addLine')}</Button>
                        <p
                            role="status"
                            aria-live="polite"
                            data-testid="balance-status"
                            data-balanced={balanced ? 'yes' : 'no'}
                            className={cn('inline-flex items-center gap-2 rounded-full px-4 py-1.5 text-[14px] font-medium', balanced ? 'bg-success-soft text-success' : 'bg-warning-soft text-warning')}
                        >
                            {balanced ? <CheckCircle2 className="size-4" aria-hidden /> : diff === 0 ? <Scale className="size-4" aria-hidden /> : <TriangleAlert className="size-4" aria-hidden />}
                            {balanced ? t('acc.entry.balanced') : diff === 0 ? t('acc.entry.enterAmounts') : t('acc.entry.outOfBalance', { amount: fmt(fromCents(Math.abs(diff))) })}
                        </p>
                    </div>
                </Card>

                <div className="no-print sticky bottom-16 z-20 -mx-4 flex flex-wrap items-center justify-between gap-3 border-t border-[var(--border)] bg-[color-mix(in_srgb,var(--surface)_88%,transparent)] px-4 py-3 backdrop-blur-xl sm:-mx-6 md:bottom-0 sm:px-6 lg:-mx-8 lg:px-8">
                    <div className="min-w-0 text-[13px] text-ink-3" data-testid="entry-problems">
                        {tried && problems.length ? <ul role="alert" className="list-disc ps-5 text-danger">{problems.map((p) => <li key={p}>{p}</li>)}</ul> : <span className="max-md:hidden">{t('acc.entry.keys')}</span>}
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button onClick={() => router.visit(entryId ? `/books/journal/${entryId}` : '/books/journal')}>{t('common.cancel')}</Button>
                        <Button type="submit" icon={<Save className="size-4" aria-hidden />} loading={busy === 'draft'} disabled={!canSave || busy !== null} data-testid="save-draft">{t('acc.entry.saveDraft')}</Button>
                        {can.journal_post ? <Button variant="primary" icon={<Send className="size-4" aria-hidden />} loading={busy === 'post'} disabled={!canSave || busy !== null} onClick={() => save(true)} data-testid="save-post">{t('acc.entry.savePost')}</Button> : null}
                    </div>
                </div>
            </form>
        </BooksPage>
    );
}
