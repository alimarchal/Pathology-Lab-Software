import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { Banknote, BookPlus, ChevronRight, Landmark, ShieldAlert, ShieldCheck } from 'lucide-react';
import { Amount, BooksPage, ErrorBox, PeriodPill, SkeletonBlock } from '@/components/books/kit';
import { Panel } from '@/components/finance/bits';
import { Badge, Card, EmptyState, LinkButton, Stat } from '@/components/ui';
import { ACC, accountName, BIG, cents, fromCents, monthEnd, monthStart, today, useApi, useBooksCan, type Account, type Overview as OverviewData, type Paged } from '@/lib/accounting';
import type { AgeingData, DimData, IncomeData, TrialBalanceData } from '@/lib/accountingReports';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';

interface Verify {
    checked: number;
    head_seq: number;
    head_hash: string | null;
    problems: string[];
    ok: boolean;
}

const ROW = 'flex min-h-11 items-center gap-3 px-4 py-2 text-[14px] text-ink transition hover:bg-hover sm:px-6';

function Pkr({ value, testId }: { value: string | null; testId: string }) {
    return <span data-testid={testId}>{value === null ? '…' : <><bdi dir="ltr" className="text-[13px] font-medium text-ink-3">PKR</bdi>{' '}<Amount value={value} /></>}</span>;
}

function StatusRow({ href, label, children }: { href: string; label: string; children: ReactNode }) {
    return (
        <li>
            <Link href={href} className={ROW}>
                <span className="min-w-0 flex-1 text-ink-2">{label}</span>
                {children}
                <ChevronRight className="size-4 shrink-0 text-ink-3 rtl:rotate-180" aria-hidden />
            </Link>
        </li>
    );
}

/** Books at a glance: four numbers, where the cash is, and whether the books are in order. */
export default function Overview() {
    const { t } = useI18n();
    const can = useBooksCan();
    const ov = useApi<OverviewData>('/accounting');
    const rep = can.reports && ov.data?.enabled === true;
    const day = today();
    const accounts = useApi<Paged<Account>>(rep ? `${ACC}/accounts` : null, { 'filter[is_group]': 0, per_page: BIG, include: 'type' });
    const tb = useApi<TrialBalanceData>(rep ? `${ACC}/reports/trial-balance` : null, { from: '2000-01-01', to: day, branch_id: 'all' });
    const month = useApi<IncomeData>(rep ? `${ACC}/reports/income-statement` : null, { from: monthStart(), to: monthEnd(), branch_id: 'all' });
    const ar = useApi<AgeingData>(rep ? `${ACC}/reports/ageing-receivables` : null, { as_of: day, branch_id: 'all' });
    const ap = useApi<AgeingData>(rep ? `${ACC}/reports/ageing-payables` : null, { as_of: day, branch_id: 'all' });
    const branches = useApi<DimData>(rep ? `${ACC}/reports/branch-pnl` : null, { from: monthStart(), to: monthEnd(), branch_id: 'all' });

    const [verify, setVerify] = useState<Verify | null>(null);
    const [verifyErr, setVerifyErr] = useState<string | null>(null);
    const [verifying, setVerifying] = useState(false);
    const runVerify = (): void => {
        setVerifying(true);
        setVerifyErr(null);
        api.get<Verify>(`${ACC}/ledger/verify`)
            .then(setVerify)
            .catch((e: unknown) => setVerifyErr(e instanceof HttpError && e.status === 429 ? t('acc.verify.throttled') : e instanceof Error ? e.message : t('common.error')))
            .finally(() => setVerifying(false));
    };
    useEffect(() => {
        if (can.ledger_verify && ov.data?.enabled) runVerify();
    }, [can.ledger_verify, ov.data?.enabled]); // eslint-disable-line react-hooks/exhaustive-deps

    const cash = useMemo(() => {
        const ids = new Map((accounts.data?.data ?? []).filter((a) => a.cash_flow === 'cash').map((a) => [a.id, a]));
        const rows = (tb.data?.rows ?? []).filter((r) => ids.has(r.account_id)).map((r) => ({ id: r.account_id, name: accountName(ids.get(r.account_id) as Account), balance: cents(r.closing_debit) - cents(r.closing_credit) }));
        return { rows: rows.sort((a, b) => b.balance - a.balance), total: rows.reduce((s, r) => s + r.balance, 0) };
    }, [accounts.data, tb.data]);

    if (ov.error) return <BooksPage title={t('nav.i.books')}><ErrorBox error={ov.error} onRetry={ov.reload} /></BooksPage>;
    if (!ov.data) return <BooksPage title={t('nav.i.books')}><Card><SkeletonBlock rows={8} /></Card></BooksPage>;
    if (!ov.data.enabled) {
        return (
            <BooksPage title={t('nav.i.books')}>
                <Card><EmptyState icon={Landmark} title={t('acc.overview.notReadyTitle')} description={t('acc.overview.notReadyHint')} /></Card>
            </BooksPage>
        );
    }

    const o = ov.data;
    const inc = month.data;
    const expenses = inc ? cents(inc.sections.cost_of_services.total) + cents(inc.sections.operating_expense.total) + cents(inc.sections.other_expense.total) : 0;
    const revenue = inc ? cents(inc.subtotals.net_revenue) + cents(inc.sections.other_income.total) : 0;
    const net = inc ? cents(inc.net_profit) : 0;
    const perBranch = [...(branches.data?.rows ?? [])].sort((a, b) => Number(b.net_revenue) - Number(a.net_revenue)).slice(0, 8);

    return (
        <BooksPage
            title={t('nav.i.books')}
            actions={
                <>
                    {can.payments_create ? <LinkButton href="/books/banks/payments" icon={<Banknote className="size-4" aria-hidden />}>{t('acc.pay.record')}</LinkButton> : null}
                    {can.journal_create ? <LinkButton href="/books/journal/new" variant="primary" icon={<BookPlus className="size-4" aria-hidden />}>{t('acc.journal.new')}</LinkButton> : null}
                </>
            }
        >
            <div className="flex flex-col gap-5">
                {can.reports ? (
                    <div className="grid grid-cols-2 gap-3 lg:grid-cols-4" data-testid="kpis">
                        <Stat label={t('acc.overview.cash')} value={<Pkr testId="kpi-cash" value={tb.data ? fromCents(cash.total) : null} />} href="/books/banks" />
                        <Stat label={t('acc.overview.receivables')} value={<Pkr testId="kpi-ar" value={ar.data ? ar.data.totals.total ?? null : null} />} hint={t('acc.overview.ownedToYou')} href="/books/reports/ageing-receivables" />
                        <Stat label={t('acc.overview.payables')} value={<Pkr testId="kpi-ap" value={ap.data ? ap.data.totals.total ?? null : null} />} hint={t('acc.overview.youOwe')} href="/books/reports/ageing-payables" />
                        <Stat label={t('acc.overview.netThisMonth')} value={<Pkr testId="kpi-net" value={inc ? fromCents(net) : null} />} hint={inc ? <span>{t('acc.overview.income')} <Amount value={fromCents(revenue)} /> · {t('acc.overview.expense')} <Amount value={fromCents(expenses)} /></span> : undefined} href="/books/reports/income-statement" />
                    </div>
                ) : null}
                {[accounts, tb, month, ar, ap].some((x) => x.error) ? <ErrorBox error={(accounts.error ?? tb.error ?? month.error ?? ar.error ?? ap.error) as HttpError} onRetry={() => { accounts.reload(); tb.reload(); month.reload(); ar.reload(); ap.reload(); }} /> : null}

                <div className="grid grid-cols-1 items-start gap-5 lg:grid-cols-2">
                    {can.reports ? (
                        <Panel title={t('acc.overview.cashAccounts')}>
                            {!tb.data || !accounts.data ? <SkeletonBlock rows={4} /> : cash.rows.length === 0 ? (
                                <p className="px-4 py-2 text-[14px] text-ink-3 sm:px-6">{t('acc.overview.noCash')}</p>
                            ) : (
                                <ul className="divide-y divide-line">
                                    {cash.rows.slice(0, 8).map((r) => (
                                        <li key={r.id}><Link href={`/books/ledger?account=${r.id}`} className={ROW}><span className="min-w-0 flex-1 truncate">{r.name}</span><Amount value={fromCents(r.balance)} /></Link></li>
                                    ))}
                                </ul>
                            )}
                        </Panel>
                    ) : null}

                    <Panel title={t('acc.overview.health')}>
                        <ul className="divide-y divide-line">
                            <StatusRow href="/books/periods" label={t('acc.overview.period')}>
                                <span className="flex items-center gap-2" data-testid="period-status"><bdi>{o.current_period.name}</bdi> <PeriodPill status={o.current_period.status} /></span>
                            </StatusRow>
                            <StatusRow href="/books/journal?filter[status]=draft" label={t('acc.overview.drafts')}>
                                <span className="font-medium tabular-nums" data-testid="draft-count">{o.counts.draft_entries}</span>
                            </StatusRow>
                            <StatusRow href={can.ledger_verify ? '/books/periods/integrity' : '/books/journal'} label={t('acc.overview.ledger')}>
                                <span data-testid="ledger-badge">
                                    {!can.ledger_verify ? (
                                        <Badge>{o.ledger_head ? t('acc.overview.chainHead', { seq: o.ledger_head.last_seq }) : t('acc.overview.noEntries')}</Badge>
                                    ) : verifying ? (
                                        <Badge>{t('acc.verify.running')}</Badge>
                                    ) : verifyErr ? (
                                        <Badge tone="warning">{verifyErr}</Badge>
                                    ) : verify?.ok ? (
                                        <Badge tone="success"><ShieldCheck className="size-3.5" aria-hidden />{t('acc.verify.ok', { n: verify.checked })}</Badge>
                                    ) : verify ? (
                                        <Badge tone="danger"><ShieldAlert className="size-3.5" aria-hidden />{t('acc.verify.bad', { n: verify.problems.length })}</Badge>
                                    ) : null}
                                </span>
                            </StatusRow>
                        </ul>
                    </Panel>

                    {can.reports && perBranch.length > 1 ? (
                        <Panel title={t('acc.overview.byBranch')} action={<Link href="/books/reports/branch-pnl" className="text-[13px] font-medium text-accent hover:underline">{t('acc.rep.branch-pnl')}</Link>}>
                            <ul className="divide-y divide-line">
                                {perBranch.map((r) => <li key={r.name} className="flex min-h-11 items-center gap-3 px-4 py-2 text-[14px] sm:px-6"><span className="min-w-0 flex-1 truncate">{r.name}</span><Amount value={r.net_revenue} /></li>)}
                            </ul>
                        </Panel>
                    ) : null}
                </div>
            </div>
        </BooksPage>
    );
}
