import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react';
import { usePage } from '@inertiajs/react';
import { ArrowRightLeft, Ban, Check, FileText, HandCoins, Landmark, ReceiptText, ShieldCheck, TrendingUp, Truck, Wallet, X } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Panel } from '@/components/finance/bits';
import { MoneyForm } from '@/components/finance/MoneyForm';
import { FormAlert, MoneyInput, useConfirm } from '@/components/form';
import { Amount, ErrorBox } from '@/components/books/kit';
import { Badge, Button, EmptyState, Sheet, Skeleton, useToast, type Tone } from '@/components/ui';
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

/** Money in / Money out: one row of plain-language buttons, what waits for the approver (only when something does), and the entries. */
export default function Money({ can }: { can: FinanceCan }) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const branches = useBranches();
    const current = useCurrentBranchId();
    const { auth } = usePage<SharedProps>().props;
    const [open, setOpen] = useState<FormKey | null>(null);
    const [limitOpen, setLimitOpen] = useState(false);
    const [version, setVersion] = useState(0);
    const options = useApi<{ data: FinanceOptions }>(`${FIN}/options`, { v: version });
    const list = useFetchList<FinanceEntry>(`${FIN}/entries`, { defaults: { sort: '-entry_date' } });
    const pending = useApi<Paged<FinanceEntry>>(can.expense_approve ? `${FIN}/entries` : null, { 'filter[status]': 'pending', per_page: 20, v: version });
    const opts = options.data?.data ?? null;
    const branchId = current ?? '';

    const tiles: Tile[] = useMemo(() => ([
        { form: 'expense', key: 'e', icon: <ReceiptText className="size-5" aria-hidden />, allowed: can.expense_create },
        { form: 'income', key: 'i', icon: <TrendingUp className="size-5" aria-hidden />, allowed: can.income_create },
        { form: 'supplier', key: 'p', icon: <Truck className="size-5" aria-hidden />, allowed: can.supplier_pay },
        { form: 'client', key: 'r', icon: <HandCoins className="size-5" aria-hidden />, allowed: can.client_receive },
        { form: 'drawer', key: 'd', icon: <Wallet className="size-5" aria-hidden />, allowed: can.cash_transfer },
        { form: 'bank', key: 't', icon: <ArrowRightLeft className="size-5" aria-hidden />, allowed: can.cash_transfer },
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
        { key: 'status', header: t('fin.col.status'), card: 'badge', required: true, value: (e) => t(`fin.status.${e.status}` as MessageKey), cell: (e) => <Badge tone={STATUS_TONE[e.status] ?? 'neutral'} dot>{t(`fin.status.${e.status}` as MessageKey)}</Badge> },
    ];

    const waiting = pending.data?.data ?? [];

    return (
        <AppLayout
            title={t('fin.title')}
            subtitle={opts?.cash_in_hand != null ? <span data-testid="cash-in-hand">{t('fin.cashInHand')}: <span className="font-semibold text-ink"><bdi dir="ltr">PKR</bdi> <Amount value={opts.cash_in_hand} /></span></span> : undefined}
            actions={can.expense_approve && opts?.enabled ? <Button icon={<ShieldCheck className="size-4" aria-hidden />} onClick={() => setLimitOpen(true)} data-testid="limit-open">{t('fin.limit.title')}</Button> : undefined}
        >
            {options.error ? <ErrorBox error={options.error} onRetry={options.reload} /> : null}
            {options.loading && !opts ? <div className="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6" role="status" aria-label={t('common.loading')}>{Array.from({ length: 6 }, (_, i) => <Skeleton key={i} className="h-14 w-full" />)}</div> : null}
            {opts && !opts.enabled ? <EmptyState icon={Landmark} title={t('fin.notEnabled')} /> : null}
            {opts?.enabled && branchId === '' ? <p role="status" className="mb-4 rounded-xl bg-warning-soft px-4 py-3 text-[14px] text-warning">{t('fin.noBranch')}</p> : null}

            {opts?.enabled && tiles.length > 0 ? (
                <div role="group" aria-label={t('fin.actions')} className="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6">
                    {tiles.map((x) => (
                        <button key={x.form} type="button" disabled={branchId === ''} onClick={() => setOpen(x.form)} data-testid={`tile-${x.form}`} title={`${t(`fin.${x.form}.title` as MessageKey)} (${x.key.toUpperCase()})`} aria-keyshortcuts={x.key}
                            className="flex h-14 min-w-0 items-center gap-2.5 rounded-2xl bg-surface px-3.5 text-start text-[14px] font-medium text-ink shadow-sm transition hover:shadow-md active:scale-[0.98] disabled:opacity-50">
                            <span className="shrink-0 text-accent">{x.icon}</span>
                            <span className="min-w-0 flex-1 leading-tight">{t(`fin.short.${x.form}` as MessageKey)}</span>
                            <kbd aria-hidden className="shrink-0 text-[11px] font-medium text-ink-3 uppercase max-lg:hidden">{x.key}</kbd>
                        </button>
                    ))}
                </div>
            ) : null}

            {waiting.length > 0 ? <PendingPanel rows={waiting} onApprove={approve} onDecline={(r) => void decline(r)} /> : null}

            <DataList<FinanceEntry>
                id="finance-money"
                title={t('fin.list.title')}
                list={list}
                rows={list.rows}
                meta={list.meta}
                error={list.error?.message ?? null}
                rowKey={(e) => e.id}
                rowActions={(e) => [
                    { key: 'file', label: t('fin.openFile', { name: e.attachment ?? '' }), icon: <FileText className="size-4 text-ink-3" aria-hidden />, onClick: () => window.open(`${FIN}/entries/${e.id}/attachment`, '_blank', 'noopener'), hidden: !e.attachment },
                    { key: 'undo', label: e.status === 'pending' ? t('fin.undo.withdraw') : t('fin.undo'), icon: <Ban className="size-4" aria-hidden />, onClick: () => void undo(e), danger: true, hidden: !e.can_reverse },
                ]}
                quickKey="status"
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
            {limitOpen && opts ? <LimitSheet threshold={opts.threshold} onClose={() => setLimitOpen(false)} onSaved={() => { setLimitOpen(false); reload(); }} /> : null}
            <span className="sr-only" data-testid="money-ready" data-user={auth?.user.id ?? ''} data-branches={branches.length} />
        </AppLayout>
    );
}

/** Entries above the limit: nothing counts until one of these is approved. */
function PendingPanel({ rows, onApprove, onDecline }: { rows: FinanceEntry[]; onApprove: (r: FinanceEntry) => void; onDecline: (r: FinanceEntry) => void }) {
    const { t } = useI18n();
    return (
        <Panel title={t('fin.pending.title')} action={<Badge tone="warning">{rows.length}</Badge>} className="mb-5" data-testid="pending-card">
            <ul className="divide-y divide-line">
                {rows.map((r) => (
                    <li key={r.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-2.5 text-[14px] sm:px-6">
                        <span className="min-w-0 flex-1">
                            <span className="font-medium">{t(`fin.kind.${r.kind}` as MessageKey)}{r.category ? ` · ${t(`fin.cat.${r.category}` as MessageKey)}` : ''}</span>
                            <span className="block text-[13px] text-ink-3"><bdi dir="ltr">{r.entry_no}</bdi> · {r.created_by}{r.note ? ` · ${r.note}` : ''}</span>
                        </span>
                        <Amount value={r.amount} strong />
                        <span className="flex gap-1.5">
                            <Button size="sm" icon={<Check className="size-3.5" aria-hidden />} aria-label={t('fin.approve.for', { no: r.entry_no })} onClick={() => onApprove(r)}>{t('fin.approve')}</Button>
                            <Button size="sm" variant="ghost" icon={<X className="size-3.5" aria-hidden />} aria-label={t('fin.decline.for', { no: r.entry_no })} onClick={() => onDecline(r)}>{t('fin.decline')}</Button>
                        </span>
                    </li>
                ))}
            </ul>
        </Panel>
    );
}

function LimitSheet({ threshold, onClose, onSaved }: { threshold: string | null; onClose: () => void; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const [limit, setLimit] = useState(threshold ?? '');
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);

    const save = (): void => {
        setBusy(true);
        setProblem(null);
        api.put(`${FIN}/settings`, { threshold: limit === '' ? null : limit })
            .then(() => { toast.success(t('fin.limit.saved')); onSaved(); })
            .catch((e: unknown) => setProblem(e instanceof HttpError ? e.message : t('fin.loadError')))
            .finally(() => setBusy(false));
    };

    return (
        <Sheet open onClose={onClose} placement="center" title={t('fin.limit.title')} description={t('fin.limit.hint')}
            footer={<><Button onClick={onClose}>{t('fin.cancel')}</Button><Button variant="primary" type="submit" form="limit-form" loading={busy}>{t('fin.limit.save')}</Button></>}>
            <form id="limit-form" className="flex flex-col gap-4" noValidate onSubmit={(e) => { e.preventDefault(); save(); }}>
                <FormAlert message={problem} />
                <MoneyInput label={t('fin.limit.field')} value={limit} onChange={setLimit} hint={threshold === null ? t('fin.limit.none') : undefined} data-testid="limit" data-autofocus />
            </form>
        </Sheet>
    );
}
