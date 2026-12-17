import type { ReactNode } from 'react';
import { BooksPage } from '@/components/books/kit';
import { ReportRunner, useUrlFilters } from '@/components/books/ReportRunner';
import { BarList, ChartFrame, DataTable } from '@/components/admin/charts';
import { fmt } from '@/lib/accounting';
import {
    ageingDoc, balanceDoc, cashFlowDoc, dimensionDoc, equityDoc, incomeDoc, trialBalanceDoc,
    type AgeingData, type BalanceData, type CashFlowData, type DimData, type DocCtx, type EquityData, type IncomeData, type ReportDoc, type TrialBalanceData,
} from '@/lib/accountingReports';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Def {
    title: MessageKey;
    hint: MessageKey;
    mode: 'range' | 'asof';
    flags?: { compare?: boolean; detail?: boolean; zero?: boolean; department?: boolean };
    build: (data: never, ctx: DocCtx) => ReportDoc;
}

const DEFS: Record<string, Def> = {
    'trial-balance': { title: 'acc.rep.trial-balance', hint: 'acc.rep.trial-balance.d', mode: 'range', flags: { zero: true, department: true }, build: (d, c) => trialBalanceDoc(d as TrialBalanceData, c) },
    'income-statement': { title: 'acc.rep.income-statement', hint: 'acc.rep.income-statement.d', mode: 'range', flags: { compare: true, department: true }, build: (d, c) => incomeDoc(d as IncomeData, c) },
    'balance-sheet': { title: 'acc.rep.balance-sheet', hint: 'acc.rep.balance-sheet.d', mode: 'asof', build: (d, c) => balanceDoc(d as BalanceData, c) },
    'cash-flow': { title: 'acc.rep.cash-flow', hint: 'acc.rep.cash-flow.d', mode: 'range', build: (d, c) => cashFlowDoc(d as CashFlowData, c) },
    'equity-changes': { title: 'acc.rep.equity-changes', hint: 'acc.rep.equity-changes.d', mode: 'range', build: (d, c) => equityDoc(d as EquityData, c) },
    'ageing-receivables': { title: 'acc.rep.ageing-receivables', hint: 'acc.rep.ageing-receivables.d', mode: 'asof', flags: { detail: true }, build: (d, c) => ageingDoc(d as AgeingData, c, 'receivables') },
    'ageing-payables': { title: 'acc.rep.ageing-payables', hint: 'acc.rep.ageing-payables.d', mode: 'asof', flags: { detail: true }, build: (d, c) => ageingDoc(d as AgeingData, c, 'payables') },
    'branch-pnl': { title: 'acc.rep.branch-pnl', hint: 'acc.rep.branch-pnl.d', mode: 'range', build: (d, c) => dimensionDoc(d as DimData, c, 'branch') },
    'department-pnl': { title: 'acc.rep.department-pnl', hint: 'acc.rep.department-pnl.d', mode: 'range', build: (d, c) => dimensionDoc(d as DimData, c, 'department') },
};

const num = (v: string): number => Number(v);

export default function Report({ report }: { report: string }) {
    const { t } = useI18n();
    const def = DEFS[report];
    const filters = useUrlFilters();
    if (!def) return null;
    const title = t(def.title);

    const chart = (data: unknown): ReactNode => {
        if (report === 'income-statement') {
            const d = data as IncomeData;
            const exp = num(d.sections.cost_of_services.total) + num(d.sections.operating_expense.total) + num(d.sections.other_expense.total);
            const rows = [{ label: t('acc.is.netRevenue'), value: Math.max(0, num(d.subtotals.net_revenue)) }, { label: t('acc.chart.expenses'), value: Math.max(0, exp) }];
            const top = d.sections.operating_expense.accounts.map((a) => ({ label: a.name, value: Math.max(0, num(a.amount)) })).sort((a, b) => b.value - a.value).slice(0, 5);
            if (rows.every((r) => r.value === 0)) return null;
            return (
                <div className="grid gap-4 lg:grid-cols-2">
                    <ChartFrame title={t('acc.chart.incomeVsExpense')} table={<DataTable head={[t('acc.col.account'), t('acc.col.amount')]} rows={rows.map((r) => [r.label, fmt(r.value)])} />}>
                        <BarList rows={rows} format={fmt} />
                    </ChartFrame>
                    {top.length ? (
                        <ChartFrame title={t('acc.chart.topExpenses')} table={<DataTable head={[t('acc.col.account'), t('acc.col.amount')]} rows={top.map((r) => [r.label, fmt(r.value)])} />}>
                            <BarList rows={top} format={fmt} color="var(--viz-2)" />
                        </ChartFrame>
                    ) : null}
                </div>
            );
        }
        if (report === 'ageing-receivables' || report === 'ageing-payables') {
            const d = data as AgeingData;
            const label = (k: string): string => t(k === 'not_due' ? 'acc.age.notDue' : k === 'over_90' ? 'acc.age.over90' : k === '1-30' ? 'acc.age.d30' : k === '31-60' ? 'acc.age.d60' : 'acc.age.d90');
            const rows = d.buckets.map((k) => ({ label: label(k), value: Math.max(0, num(d.totals[k] ?? '0')) }));
            if (rows.every((r) => r.value === 0)) return null;
            return (
                <ChartFrame title={t('acc.chart.ageing')} table={<DataTable head={[t('acc.age.bucket'), t('acc.col.amount')]} rows={rows.map((r) => [r.label, fmt(r.value)])} />}>
                    <BarList rows={rows} format={fmt} color={report === 'ageing-payables' ? 'var(--viz-2)' : 'var(--viz-1)'} />
                </ChartFrame>
            );
        }
        if (report === 'branch-pnl' || report === 'department-pnl') {
            const d = data as DimData;
            const rows = d.rows.map((r) => ({ label: r.name, value: Math.max(0, num(r.net_revenue)) })).filter((r) => r.value > 0).sort((a, b) => b.value - a.value).slice(0, 12);
            if (!rows.length) return null;
            return (
                <ChartFrame title={t('acc.chart.netRevenueBy', { by: report === 'branch-pnl' ? t('acc.col.branch') : t('acc.col.department') })} table={<DataTable head={[t('acc.col.name'), t('acc.is.netRevenue')]} rows={rows.map((r) => [r.label, fmt(r.value)])} />}>
                    <BarList rows={rows} format={fmt} />
                </ChartFrame>
            );
        }
        return null;
    };

    return (
        <BooksPage title={title} subtitle={t(def.hint)} crumbs={[{ label: t('acc.nav.reports'), href: '/books/reports' }, { label: title }]}>
            <ReportRunner<never>
                reportKey={report}
                title={title}
                mode={def.mode}
                flags={def.flags}
                filters={filters}
                build={def.build}
                chart={chart}
            />
        </BooksPage>
    );
}
