import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react';
import { usePage } from '@inertiajs/react';
import { ArrowRightLeft, Ban, Check, FileText, HandCoins, Landmark, ReceiptText, TrendingUp, Truck, Wallet, X } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { MoneyForm } from '@/components/finance/MoneyForm';
import { MoneyInput, useConfirm } from '@/components/form';
import { Amount, ErrorBox } from '@/components/books/kit';
import { Badge, Button, Card, EmptyState, Skeleton, useToast, type Tone } from '@/components/ui';
import { useApi, useBranches, useCurrentBranchId, type Paged } from '@/lib/accounting';
import { FIN, isEditableTarget, type FinanceCan, type FinanceEntry, type FinanceOptions, type FormKey } from '@/lib/finance';
import { formatDate } from '@/lib/format';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import type { SharedProps } from '@/types/shared';

interface Tile {
    form: FormKey;
    key: string;
    icon: ReactNode;
    allowed: boolean;
}

const KINDS = ['expense', 'income', 'supplier_payment', 'client_receipt', 'drawer_topup', 'drawer_withdrawal', 'cash_to_bank', 'bank_to_cash'] as const;
const STATUS_TONE: Record<string, Tone> = { posted: 'success', pending: 'warning', rejected: 'danger', reversed: 'neutral' };

/** Money in / Money out: six big plain-language buttons, the latest entries, and (for approvers) what waits for them. */
export default function Money({ can }: { can: FinanceCan }) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const branches = useBranches();
    const current = useCurrentBranchId();
    const { auth } = usePage<SharedProps>().props;
    const [open, setOpen] = useState<FormKey | null>(null);
    const [version, setVersion] = useState(0);
    const options = useApi<{ data: FinanceOptions }>(`${FIN}/options`, { v: version });
    const list = useFetchList<FinanceEntry>(`${FIN}/entries`, { defaults: { sort: '-entry_date' } });
    const pending = useApi<Paged<FinanceEntry>>(can.expense_approve ? `${FIN}/entries` : null, { 'filter[status]': 'pending', per_page: 20, v: version });
    const opts = options.data?.data ?? null;
    const branchId = current ?? '';

    const tiles: Tile[] = useMemo(() => ([
        { form: 'expense', key: 'e', icon: <ReceiptText className="size-6" aria-hidden />, allowed: can.expense_create },
        { form: 'income', key: 'i', icon: <TrendingUp className="size-6" aria-hidden />, allowed: can.income_create },
        { form: 'supplier', key: 'p', icon: <Truck className="size-6" aria-hidden />, allowed: can.supplier_pay },
        { form: 'client', key: 'r', icon: <HandCoins className="size-6" aria-hidden />, allowed: can.client_receive },
        { form: 'drawer', key: 'd', icon: <Wallet className="size-6" aria-hidden />, allowed: can.cash_transfer },
        { form: 'bank', key: 't', icon: <ArrowRightLeft className="size-6" aria-hidden />, allowed: can.cash_transfer },
    ] satisfies Tile[]).filter((x) => x.allowed), [can]);

    const canRecord = opts?.enabled === true && branchId !== '';
    const reload = useCallback(() => { list.reload(); setVersion((v) => v + 1); }, [list]);

    // keyboard-first: press the letter on the button to open its form (ignored while typing or while a dialog is open)
    useEffect(() => {
        const onKey = (e: KeyboardEvent): void => {
            if (e.ctrlKey || e.metaKey || e.altKey || isEditableTarget(e.target) || document.querySelector('[role="dialog"]') || !canRecord) return;
            const hit = tiles.find((x) => x.key === e.key.toLowerCase());
            if (hit) {
                e.preventDefault();
                setOpen(hit.form);
            }
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [tiles, canRecord]);

    const fail = (e: unknown): void => { toast.error(e instanceof HttpError ? e.message : t('fin.loadError')); };

    const undo = useCallback(async (row: FinanceEntry): Promise<void> => {
        const r = await confirm({ title: t('fin.undo.title'), description: t('fin.undo.hint'), danger: true, confirmLabel: row.status === 'pending' ? t('fin.undo.withdraw') : t('fin.undo'), reason: { required: true, minLength: 3, label: t('fin.undo.reason') } });
        if (!r.confirmed) return;
        api.post(`${FIN}/entries/${row.id}/reverse`, { reason: r.reason }).then(() => { toast.success(t('fin.undo.done')); reload(); }).catch(fail);
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [confirm, t, reload]);

    const approve = (row: FinanceEntry): void => {
        api.post(`${FIN}/entries/${row.id}/approve`).then(() => { toast.success(t('fin.approved')); reload(); }).catch(fail);
    };
    const decline = async (row: FinanceEntry): Promise<void> => {
        const r = await confirm({ title: t('fin.decline.title'), danger: true, confirmLabel: t('fin.decline'), reason: { required: true, minLength: 3, label: t('fin.decline.reason') } });
        if (!r.confirmed) return;
        api.post(`${FIN}/entries/${row.id}/reject`, { reason: r.reason }).then(() => { toast.success(t('fin.declined')); reload(); }).catch(fail);
    };

    const what = (e: FinanceEntry): string => `${t(`fin.kind.${e.kind}` as MessageKey)}${e.category ? ` · ${t(`fin.cat.${e.category}` as MessageKey)}` : ''}`;
    const forWhom = (e: FinanceEntry): string => e.supplier ?? e.client ?? e.note ?? '';
    const moneyIn = (e: FinanceEntry): string => `${t(`fin.from.${e.method}` as MessageKey)}${e.bank ? ` · ${e.bank}` : ''}`;

    const filters: FilterDef[] = [
        { key: 'entry_no', type: 'text', label: t('fin.col.no') },
        { key: 'date', type: 'dateRange', label: t('fin.filter.date'), fromKey: 'from', toKey: 'to' },
        { key: 'kind', type: 'select', label: t('fin.filter.kind'), options: KINDS.map((k) => ({ value: k, label: t(`fin.kind.${k}` as MessageKey) })) },
        { key: 'status', type: 'select', label: t('fin.filter.status'), options: ['posted', 'pending', 'rejected', 'reversed'].map((s) => ({ value: s, label: t(`fin.status.${s}` as MessageKey) })) },
        { key: 'mine', type: 'boolean', label: t('fin.filter.mine') },
    ];

    const columns: DataListColumn<FinanceEntry>[] = [
        { key: 'date', header: t('fin.col.date'), sortKey: 'entry_date', required: true, card: 'subtitle', cell: (e) => formatDate(e.entry_date), value: (e) => formatDate(e.entry_date) },
        { key: 'no', header: t('fin.col.no'), show: 'lg', cell: (e) => <bdi dir="ltr" className="ltr-iso">{e.entry_no}</bdi>, value: (e) => e.entry_no },
        { key: 'what', header: t('fin.col.what'), required: true, card: 'title', printWidth: 2, cell: (e) => what(e), value: what },
        { key: 'for', header: t('fin.col.for'), show: 'lg', cell: (e) => <span className="block max-w-56 truncate" title={forWhom(e)}>{forWhom(e)}</span>, value: forWhom },
        { key: 'from', header: t('fin.col.from'), show: 'xl', cell: moneyIn, value: moneyIn },
        { key: 'amount', header: t('fin.col.amount'), sortKey: 'amount', align: 'end', required: true, cell: (e) => <Amount value={e.amount} />, value: (e) => e.amount },
        { key: 'by', header: t('fin.col.by'), show: 'xl', cell: (e) => e.created_by ?? '', value: (e) => e.created_by ?? '' },
        {
            key: 'file', header: t('fin.file'), show: 'xl', card: 'hidden', value: (e) => e.attachment ?? '',
            cell: (e) => (e.attachment ? <a className="inline-flex items-center gap-1 text-accent hover:underline" href={`${FIN}/entries/${e.id}/attachment`} target="_blank" rel="noreferrer" aria-label={t('fin.openFile', { name: e.attachment })}><FileText className="size-4" aria-hidden /></a> : null),
        },
        {
            key: 'status', header: t('fin.col.status'), card: 'badge', required: true, value: (e) => t(`fin.status.${e.status}` as MessageKey),
            cell: (e) => (
                <span className="inline-flex flex-wrap items-center gap-2">
                    <Badge tone={STATUS_TONE[e.status] ?? 'neutral'} dot>{t(`fin.status.${e.status}` as MessageKey)}</Badge>
                    {e.can_reverse ? <Button size="sm" variant="ghost" icon={<Ban className="size-3.5" aria-hidden />} aria-label={t('fin.undo.for', { no: e.entry_no })} onClick={(ev) => { ev.stopPropagation(); void undo(e); }}>{e.status === 'pending' ? t('fin.undo.withdraw') : t('fin.undo')}</Button> : null}
                </span>
            ),
        },
    ];

    return (
        <AppLayout title={t('fin.title')} crumbs={[{ label: t('fin.crumb') }, { label: t('fin.title') }]}>
            <div className="mb-6 flex flex-wrap items-start justify-between gap-3">
                <p className="max-w-3xl text-[15px] text-ink-2">{t('fin.subtitle')}</p>
                {opts?.cash_in_hand != null ? (
                    <Card className="flex items-center gap-3 px-4 py-3" data-testid="cash-in-hand">
                        <CashBadge />
                        <div>
                            <p className="text-[12px] text-ink-3">{t('fin.cashInHand')}</p>
                            <p className="text-lg font-semibold tabular-nums"><bdi dir="ltr" className="me-1 text-[12px] font-medium text-ink-3">PKR</bdi><Amount value={opts.cash_in_hand} /></p>
                        </div>
                    </Card>
                ) : null}
            </div>

            {options.error ? <ErrorBox error={options.error} onRetry={options.reload} /> : null}
            {options.loading && !opts ? <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3" role="status" aria-label={t('common.loading')}>{Array.from({ length: 6 }, (_, i) => <Skeleton key={i} className="h-28 w-full" />)}</div> : null}
            {opts && !opts.enabled ? <EmptyState icon={Landmark} title={t('fin.notEnabled')} /> : null}
            {opts?.enabled && branchId === '' ? <p role="status" className="mb-4 rounded-2xl bg-warning-soft px-5 py-3 text-[14px] text-warning">{t('fin.noBranch')}</p> : null}

            {opts?.enabled ? (
                <section aria-labelledby="fin-actions" className="mb-8">
                    <h2 id="fin-actions" className="mb-3 text-[13px] font-semibold tracking-wide text-ink-3 uppercase">{t('fin.actions')}</h2>
                    <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                        {tiles.map((x) => (
                            <button key={x.form} type="button" disabled={branchId === ''} onClick={() => setOpen(x.form)} data-testid={`tile-${x.form}`}
                                className="group flex min-h-28 items-start gap-4 rounded-2xl bg-surface p-5 text-start shadow-[var(--shadow-sm)] ring-1 ring-line transition hover:shadow-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--accent)] disabled:opacity-50">
                                <span className="grid size-12 shrink-0 place-items-center rounded-xl bg-accent-soft text-accent">{x.icon}</span>
                                <span className="min-w-0">
                                    <span className="flex items-center gap-2 text-[17px] font-semibold text-ink">{t(`fin.${x.form}.title` as MessageKey)}<kbd className="rounded-md bg-[var(--hover)] px-1.5 py-0.5 text-[11px] font-medium text-ink-3 uppercase" aria-label={t('fin.key', { key: x.key.toUpperCase() })}>{x.key}</kbd></span>
                                    <span className="mt-1 block text-[14px] text-ink-2">{t(`fin.${x.form}.desc` as MessageKey)}</span>
                                </span>
                            </button>
                        ))}
                    </div>
                </section>
            ) : null}

            {can.expense_approve && opts ? <ApprovalPanel rows={pending.data?.data ?? []} loading={pending.loading} threshold={opts.threshold} onApprove={approve} onDecline={(r) => void decline(r)} onLimit={reload} /> : null}

            <DataList<FinanceEntry>
                id="finance-money"
                title={t('fin.list.title')}
                list={list}
                rows={list.rows}
                meta={list.meta}
                error={list.error?.message ?? null}
                rowKey={(e) => e.id}
                searchKey="entry_no"
                searchPlaceholder={t('fin.list.search')}
                filters={filters}
                columns={columns}
                emptyTitle={t('fin.list.empty')}
                emptyDescription={t('fin.list.emptyHint')}
            />

            {open && opts && canRecord ? (
                <MoneyForm form={open} options={opts} branchId={branchId} onClose={() => setOpen(null)} onSaved={() => { setOpen(null); reload(); }} />
            ) : null}
            <span className="sr-only" data-testid="money-ready" data-user={auth?.user.id ?? ''} data-branches={branches.length} />
        </AppLayout>
    );
}

function CashBadge() {
    return <span className="grid size-10 place-items-center rounded-xl bg-success-soft text-success"><Wallet className="size-5" aria-hidden /></span>;
}

function ApprovalPanel({ rows, loading, threshold, onApprove, onDecline, onLimit }: { rows: FinanceEntry[]; loading: boolean; threshold: string | null; onApprove: (r: FinanceEntry) => void; onDecline: (r: FinanceEntry) => void; onLimit: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const [limit, setLimit] = useState(threshold ?? '');
    const [busy, setBusy] = useState(false);
    useEffect(() => { setLimit(threshold ?? ''); }, [threshold]);

    const save = (): void => {
        setBusy(true);
        api.put(`${FIN}/settings`, { threshold: limit === '' ? null : limit })
            .then(() => { toast.success(t('fin.limit.saved')); onLimit(); })
            .catch((e: unknown) => toast.error(e instanceof HttpError ? e.message : t('fin.loadError')))
            .finally(() => setBusy(false));
    };

    return (
        <div className="mb-8 grid gap-4 lg:grid-cols-[2fr_1fr]">
            <Card className="p-5" data-testid="pending-card">
                <h2 className="text-[17px] font-semibold text-ink">{t('fin.pending.title')}</h2>
                <p className="mb-3 text-[13px] text-ink-3">{t('fin.pending.hint')}</p>
                {loading && rows.length === 0 ? <Skeleton className="h-10 w-full" /> : rows.length === 0 ? <p className="text-[14px] text-ink-3">{t('fin.list.empty')}</p> : (
                    <ul className="divide-y divide-line">
                        {rows.map((r) => (
                            <li key={r.id} className="flex flex-wrap items-center justify-between gap-3 py-2.5">
                                <span className="min-w-0 text-[14px]"><bdi dir="ltr" className="ltr-iso font-medium">{r.entry_no}</bdi> · {t(`fin.kind.${r.kind}` as MessageKey)}{r.category ? ` · ${t(`fin.cat.${r.category}` as MessageKey)}` : ''} · <Amount value={r.amount} strong /> <span className="text-ink-3">· {r.created_by}</span></span>
                                <span className="flex gap-2">
                                    <Button size="sm" variant="primary" icon={<Check className="size-3.5" aria-hidden />} aria-label={t('fin.approve.for', { no: r.entry_no })} onClick={() => onApprove(r)}>{t('fin.approve')}</Button>
                                    <Button size="sm" icon={<X className="size-3.5" aria-hidden />} aria-label={t('fin.decline.for', { no: r.entry_no })} onClick={() => onDecline(r)}>{t('fin.decline')}</Button>
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
            </Card>
            <Card className="p-5">
                <h2 className="text-[17px] font-semibold text-ink">{t('fin.limit.title')}</h2>
                <p className="mb-3 text-[13px] text-ink-3">{t('fin.limit.hint')}</p>
                <form className="flex flex-col gap-3" noValidate onSubmit={(e) => { e.preventDefault(); save(); }}>
                    <MoneyInput label={t('fin.limit.field')} value={limit} onChange={setLimit} hint={threshold === null ? t('fin.limit.none') : undefined} data-testid="limit" />
                    <Button type="submit" loading={busy}>{t('fin.limit.save')}</Button>
                </form>
            </Card>
        </div>
    );
}
