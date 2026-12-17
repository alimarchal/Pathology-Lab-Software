import { useEffect, useMemo, useState } from 'react';
import { Link } from '@inertiajs/react';
import { BookPlus, Banknote, CheckCircle2, FileBarChart, Landmark, Receipt, ShieldAlert, ShieldCheck } from 'lucide-react';
import { BarList, ChartFrame, DataTable } from '@/components/admin/charts';
import { Amount, BooksPage, ErrorBox, PeriodPill, SkeletonBlock, Stat } from '@/components/books/kit';
import { Badge, Button, Card, CardHeader, EmptyState } from '@/components/ui';
import { ACC, accountName, BIG, cents, fmt, fromCents, monthEnd, monthStart, today, useApi, useBooksCan, type Account, type Overview as OverviewData, type Paged } from '@/lib/accounting';
import type { AgeingData, DimData, IncomeData, TrialBalanceData } from '@/lib/accountingReports';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';

interface Verify {
    checked: number;
    head_seq: number;
    head_hash: string | null;
    problems: string[];
    ok: boolean;
}

const short = (h: string | null): string => (h ? `${h.slice(0, 10)}…${h.slice(-6)}` : '');

/** Books at a glance: cash, receivables, payables, this month's result, ledger health and the period state. */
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

    if (ov.error) return <BooksPage title={t('acc.nav.overview')}><ErrorBox error={ov.error} onRetry={ov.reload} /></BooksPage>;
    if (!ov.data) return <BooksPage title={t('acc.nav.overview')}><Card><SkeletonBlock rows={8} /></Card></BooksPage>;
    if (!ov.data.enabled) {
        return (
            <BooksPage title={t('acc.nav.overview')}>
                <Card><EmptyState icon={Landmark} title={t('acc.overview.notReadyTitle')} description={t('acc.overview.notReadyHint')} /></Card>
            </BooksPage>
        );
    }

    const o = ov.data;
    const inc = month.data;
    const expenses = inc ? cents(inc.sections.cost_of_services.total) + cents(inc.sections.operating_expense.total) + cents(inc.sections.other_expense.total) : 0;
    const revenue = inc ? cents(inc.subtotals.net_revenue) + cents(inc.sections.other_income.total) : 0;
    const net = inc ? cents(inc.net_profit) : 0;
    const branchBars = (branches.data?.rows ?? []).map((r) => ({ label: r.name, value: Math.max(0, Number(r.net_revenue)) })).filter((r) => r.value > 0).sort((a, b) => b.value - a.value).slice(0, 8);

    return (
        <BooksPage
            title={t('acc.nav.overview')}
            subtitle={t('acc.overview.intro')}
            actions={
                <>
                    {can.journal_create ? <Link href="/books/journal/new"><Button variant="primary" icon={<BookPlus className="size-4" aria-hidden />}>{t('acc.journal.new')}</Button></Link> : null}
                    {can.payments_create ? <Link href="/books/banks/payments"><Button icon={<Banknote className="size-4" aria-hidden />}>{t('acc.pay.record')}</Button></Link> : null}
                </>
            }
        >
            <div className="flex flex-col gap-5">
                {can.reports ? (
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4" data-testid="kpis">
                        <Stat label={t('acc.overview.cash')} testId="kpi-cash" value={tb.data ? <Amount value={fromCents(cash.total)} /> : '…'} note={t('acc.overview.cashNote', { n: cash.rows.length })} href="/books/banks" />
                        <Stat label={t('acc.overview.receivables')} testId="kpi-ar" value={ar.data ? <Amount value={ar.data.totals.total} /> : '…'} note={t('acc.overview.ownedToYou')} href="/books/reports/ageing-receivables" />
                        <Stat label={t('acc.overview.payables')} testId="kpi-ap" value={ap.data ? <Amount value={ap.data.totals.total} /> : '…'} note={t('acc.overview.youOwe')} href="/books/reports/ageing-payables" />
                        <Stat label={t('acc.overview.netThisMonth')} testId="kpi-net" value={inc ? <Amount value={fromCents(net)} /> : '…'} tone={inc ? (net < 0 ? 'danger' : 'success') : undefined} note={t('acc.overview.monthNote', { month: formatDate(monthStart()).replace(/^\d+\s/, '') })} href="/books/reports/income-statement" />
                    </div>
                ) : null}
                {[accounts, tb, month, ar, ap].some((x) => x.error) ? <ErrorBox error={(accounts.error ?? tb.error ?? month.error ?? ar.error ?? ap.error) as HttpError} onRetry={() => { accounts.reload(); tb.reload(); month.reload(); ar.reload(); ap.reload(); }} /> : null}

                <div className="grid grid-cols-1 gap-5 lg:grid-cols-2">
                    {can.reports ? (
                        <ChartFrame
                            title={t('acc.overview.incomeVsExpense')}
                            subtitle={t('acc.overview.thisMonth')}
                            table={<DataTable head={[t('acc.col.name'), t('acc.col.amount')]} rows={[[t('acc.overview.income'), fmt(fromCents(revenue))], [t('acc.overview.expense'), fmt(fromCents(expenses))], [t('acc.is.netProfit'), fmt(fromCents(net))]]} />}
                        >
                            {inc ? (
                                revenue === 0 && expenses === 0 ? <p className="py-8 text-center text-[14px] text-ink-3">{t('acc.overview.noActivity')}</p> : <BarList format={fmt} rows={[{ label: t('acc.overview.income'), value: revenue / 100 }, { label: t('acc.overview.expense'), value: expenses / 100 }]} />
                            ) : <SkeletonBlock rows={3} />}
                        </ChartFrame>
                    ) : null}

                    {can.reports ? (
                        <Card>
                            <CardHeader title={t('acc.overview.cashAccounts')} action={<Link href="/books/banks" className="text-[13px] text-accent hover:underline">{t('acc.overview.manage')}</Link>} />
                            {!tb.data || !accounts.data ? <SkeletonBlock rows={4} /> : cash.rows.length === 0 ? (
                                <p className="px-6 pb-6 text-[14px] text-ink-3">{t('acc.overview.noCash')}</p>
                            ) : (
                                <ul className="divide-y divide-line px-6 pb-4">
                                    {cash.rows.slice(0, 8).map((r) => (
                                        <li key={r.id} className="flex items-center justify-between gap-3 py-2.5 text-[14px]">
                                            <Link href={`/books/ledger?account=${r.id}`} className="min-w-0 truncate text-ink hover:text-accent">{r.name}</Link>
                                            <Amount value={fromCents(r.balance)} />
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Card>
                    ) : null}

                    <Card>
                        <CardHeader title={t('acc.overview.health')} />
                        <dl className="grid grid-cols-1 gap-x-6 gap-y-4 px-6 pb-6 sm:grid-cols-2">
                            <div>
                                <dt className="text-[12px] font-semibold tracking-wide text-ink-3 uppercase">{t('acc.overview.period')}</dt>
                                <dd className="mt-1 flex items-center gap-2 text-[15px] text-ink" data-testid="period-status"><bdi>{o.current_period.name}</bdi> <PeriodPill status={o.current_period.status} /></dd>
                                <dd className="mt-0.5 text-[13px] text-ink-3"><Link href="/books/periods" className="hover:text-accent">{t('acc.overview.managePeriods')}</Link></dd>
                            </div>
                            <div>
                                <dt className="text-[12px] font-semibold tracking-wide text-ink-3 uppercase">{t('acc.overview.drafts')}</dt>
                                <dd className="mt-1 text-[15px] text-ink" data-testid="draft-count">{o.counts.draft_entries}</dd>
                                <dd className="mt-0.5 text-[13px] text-ink-3"><Link href="/books/journal?filter[status]=draft" className="hover:text-accent">{t('acc.overview.reviewDrafts')}</Link></dd>
                            </div>
                            <div className="sm:col-span-2">
                                <dt className="text-[12px] font-semibold tracking-wide text-ink-3 uppercase">{t('acc.overview.ledger')}</dt>
                                <dd className="mt-1 flex flex-wrap items-center gap-2" data-testid="ledger-badge">
                                    {!can.ledger_verify ? (
                                        <Badge tone="neutral">{o.ledger_head ? t('acc.overview.chainHead', { seq: o.ledger_head.last_seq }) : t('acc.overview.noEntries')}</Badge>
                                    ) : verifying ? (
                                        <Badge tone="neutral">{t('acc.verify.running')}</Badge>
                                    ) : verifyErr ? (
                                        <Badge tone="warning">{verifyErr}</Badge>
                                    ) : verify?.ok ? (
                                        <Badge tone="success" dot><span className="inline-flex items-center gap-1"><ShieldCheck className="size-3.5" aria-hidden />{t('acc.verify.ok', { n: verify.checked })}</span></Badge>
                                    ) : verify ? (
                                        <Badge tone="danger" dot><span className="inline-flex items-center gap-1"><ShieldAlert className="size-3.5" aria-hidden />{t('acc.verify.bad', { n: verify.problems.length })}</span></Badge>
                                    ) : null}
                                    {o.ledger_head ? <span className="text-[13px] text-ink-3">#{o.ledger_head.last_seq} <bdi dir="ltr" className="font-mono">{short(o.ledger_head.last_hash)}</bdi></span> : null}
                                    {can.ledger_verify ? <Link href="/books/periods/integrity" className="text-[13px] text-accent hover:underline">{t('acc.overview.integrity')}</Link> : null}
                                </dd>
                            </div>
                        </dl>
                    </Card>

                    {can.reports && branchBars.length > 1 ? (
                        <ChartFrame title={t('acc.overview.byBranch')} subtitle={t('acc.overview.thisMonth')} table={<DataTable head={[t('acc.col.branch'), t('acc.is.netRevenue')]} rows={branchBars.map((r) => [r.label, fmt(r.value)])} />}>
                            <BarList rows={branchBars} format={fmt} />
                        </ChartFrame>
                    ) : (
                        <Card>
                            <CardHeader title={t('acc.overview.shortcuts')} />
                            <ul className="grid grid-cols-1 gap-2 px-6 pb-6 sm:grid-cols-2">
                                {[
                                    { href: '/books/reports/trial-balance', label: t('acc.rep.trial-balance'), icon: FileBarChart, show: can.reports },
                                    { href: '/books/reports/balance-sheet', label: t('acc.rep.balance-sheet'), icon: CheckCircle2, show: can.reports },
                                    { href: '/books/banks', label: t('acc.nav.banks'), icon: Landmark, show: true },
                                    { href: '/books/banks/payments', label: t('acc.pay.title'), icon: Receipt, show: true },
                                ].filter((x) => x.show).map((x) => (
                                    <li key={x.href}><Link href={x.href} className="flex items-center gap-3 rounded-xl px-3 py-2.5 text-[14px] text-ink hover:bg-hover"><x.icon className="size-4 text-ink-3" aria-hidden />{x.label}</Link></li>
                                ))}
                            </ul>
                        </Card>
                    )}
                </div>
            </div>
        </BooksPage>
    );
}
