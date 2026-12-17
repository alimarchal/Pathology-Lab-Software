import { fmt } from '@/lib/accounting';
import { formatDate } from '@/lib/format';
import type { MessageKey } from '@/lib/i18n';

/**
 * Every report is turned into ONE neutral table document: columns + typed rows. The same document is rendered on screen, in the A4 print
 * view, exported as CSV and posted to the server PDF endpoint, so the four outputs can never disagree.
 */
export interface DocCol {
    key: string;
    label: string;
    /** numeric column: right-aligned (end), tabular, formatted as an amount */
    num?: boolean;
    /** ISO date cell: shown in the user's format, exported as ISO */
    date?: boolean;
    /** relative width for the server PDF */
    width?: number;
}

export type DocRowKind = 'section' | 'line' | 'subtotal' | 'total' | 'note';

export interface DocRow {
    kind: DocRowKind;
    /** raw values: amounts as decimal strings ("1250.00"), text as is */
    cells: string[];
    indent?: number;
    /** screen-only drill-down */
    href?: string;
    /** which cell holds the drill-down label (default 0 or 1) */
    linkCell?: number;
}

export interface DocCheck {
    ok: boolean;
    label: string;
}

export interface ReportDoc {
    columns: DocCol[];
    rows: DocRow[];
    checks: DocCheck[];
    /** extra facts shown above the table (e.g. "Net profit") */
    facts: Array<{ label: string; value: string; amount?: boolean }>;
}

type Tr = (key: MessageKey, vars?: Record<string, string | number>) => string;

export interface DocCtx {
    t: Tr;
    from: string;
    to: string;
    asOf: string;
    branch: string;
}

const Z = '0.00';

const ledgerHref = (id: string, c: DocCtx, asOf = false): string => {
    const q = new URLSearchParams({ account: id, branch_id: c.branch, to: asOf ? c.asOf : c.to });
    if (!asOf) q.set('from', c.from);
    return `/books/ledger?${q.toString()}`;
};

// ------------------------------------------------------------------------------------------------ shapes (subset the UI reads)

interface TbRow { account_id: string; code: string; name: string; type: string; opening_debit: string; opening_credit: string; debit: string; credit: string; closing_debit: string; closing_credit: string }
export interface TrialBalanceData { rows: TbRow[]; totals: Record<string, string>; balanced: boolean }

interface Line { account_id: string; code: string; name: string; amount: string; previous?: string }
interface Sec { total: string; previous_total?: string; accounts: Line[] }
export interface IncomeData {
    sections: Record<'revenue' | 'contra_revenue' | 'cost_of_services' | 'operating_expense' | 'other_income' | 'other_expense', Sec>;
    subtotals: Record<'net_revenue' | 'gross_profit' | 'operating_profit' | 'net_profit', string> & { previous?: Record<string, string> };
    net_profit: string;
    compare: { from: string; to: string } | null;
}

interface BsGroup { total: string; accounts: Line[] }
export interface BalanceData {
    assets: { current: BsGroup; noncurrent: BsGroup; total: string };
    liabilities: { current: BsGroup; noncurrent: BsGroup; total: string };
    equity: { total: string; accounts: Line[]; earnings_previous_years: string; earnings_current_year: string };
    liabilities_and_equity: string;
    balanced: boolean;
}

interface CfGroup { total: string; lines: Line[] }
export interface CashFlowData { operating: CfGroup; investing: CfGroup; financing: CfGroup; net_change: string; opening_cash: string; closing_cash: string; reconciles: boolean }

export interface EquityData {
    accounts: Array<{ account_id: string; code: string; name: string; opening: string; increase: string; decrease: string; closing: string }>;
    earnings_brought_forward: string;
    profit_for_period: string;
    opening_equity: string;
    closing_equity: string;
}

export interface AgeingParty { party_id: string; party_type: string; name: string; mrn: string | null; total: string; unapplied: string; documents?: Array<{ type: string; id: string; number: string | null; due_date: string | null; open: string; bucket: string }>; [bucket: string]: unknown }
export interface AgeingData { buckets: string[]; parties: AgeingParty[]; totals: Record<string, string>; control_balance: string; control_difference: string }

export interface DimRow { id: string | null; name: string; revenue: string; contra_revenue: string; cost_of_services: string; operating_expense: string; other_income: string; other_expense: string; net_revenue: string; gross_profit: string; operating_profit: string; net_profit: string }
export interface DimData { rows: DimRow[]; totals: Omit<DimRow, 'id' | 'name'> }

export interface LedgerRow { line_id: string; date: string; voucher: string; description: string | null; branch?: string; branch_id?: string; debit: string; credit: string; balance: string }
export interface StatementData {
    account: { id: string; code: string; name: string; normal_balance: string };
    from: string;
    to: string;
    total_lines: number;
    page: number;
    per_page: number;
    opening_balance: string;
    total_debit: string;
    total_credit: string;
    closing_balance: string;
    rows: LedgerRow[];
}
export interface GeneralLedgerData {
    truncated: boolean;
    accounts: Array<{ account: { id: string; code: string; name: string; normal_balance: string }; opening_balance: string; total_debit: string; total_credit: string; closing_balance: string; total_lines: number; truncated: boolean; rows: LedgerRow[] }>;
}

// ------------------------------------------------------------------------------------------------ builders

const c2 = (key: string, label: string, width = 1): DocCol => ({ key, label, num: true, width });

export function trialBalanceDoc(d: TrialBalanceData, c: DocCtx): ReportDoc {
    const { t } = c;
    const columns: DocCol[] = [{ key: 'code', label: t('acc.col.code'), width: 1 }, { key: 'name', label: t('acc.col.account'), width: 3.2 },
        c2('od', t('acc.col.openingDr')), c2('oc', t('acc.col.openingCr')), c2('dr', t('acc.col.debit')), c2('cr', t('acc.col.credit')), c2('cd', t('acc.col.closingDr')), c2('cc', t('acc.col.closingCr'))];
    const rows: DocRow[] = [];
    for (const type of ['ASSET', 'LIABILITY', 'EQUITY', 'INCOME', 'EXPENSE']) {
        const part = d.rows.filter((r) => r.type === type);
        if (!part.length) continue;
        rows.push({ kind: 'section', cells: [t(`acc.type.${type}` as MessageKey), '', '', '', '', '', '', ''] });
        for (const r of part) rows.push({ kind: 'line', cells: [r.code, r.name, r.opening_debit, r.opening_credit, r.debit, r.credit, r.closing_debit, r.closing_credit], href: ledgerHref(r.account_id, c), linkCell: 1 });
    }
    const tt = d.totals;
    rows.push({ kind: 'total', cells: ['', t('acc.total'), tt.opening_debit ?? Z, tt.opening_credit ?? Z, tt.debit ?? Z, tt.credit ?? Z, tt.closing_debit ?? Z, tt.closing_credit ?? Z] });
    return { columns, rows, checks: [{ ok: d.balanced, label: d.balanced ? t('acc.check.tbOk') : t('acc.check.tbBad') }], facts: [] };
}

export function incomeDoc(d: IncomeData, c: DocCtx): ReportDoc {
    const { t } = c;
    const cmp = d.compare !== null;
    const columns: DocCol[] = [{ key: 'name', label: t('acc.col.account'), width: 4 }, c2('amt', t('acc.col.amount'))];
    if (cmp) columns.push(c2('prev', t('acc.col.previous')), c2('chg', t('acc.col.change')));
    const row = (kind: DocRowKind, label: string, cur: string, prev: string | undefined, extra: Partial<DocRow> = {}): DocRow => ({
        kind, cells: cmp ? [label, cur, prev ?? Z, (Number(cur) - Number(prev ?? 0)).toFixed(2)] : [label, cur], ...extra,
    });
    const rows: DocRow[] = [];
    const section = (key: keyof IncomeData['sections']): void => {
        const s = d.sections[key];
        if (!s.accounts.length && Number(s.total) === 0) return;
        rows.push({ kind: 'section', cells: cmp ? [t(`acc.is.${key}` as MessageKey), '', '', ''] : [t(`acc.is.${key}` as MessageKey), ''] });
        for (const a of s.accounts) rows.push(row('line', `${a.code}  ${a.name}`, a.amount, a.previous, { indent: 1, href: ledgerHref(a.account_id, c), linkCell: 0 }));
        rows.push(row('subtotal', t('acc.is.totalOf', { name: t(`acc.is.${key}` as MessageKey) }), s.total, s.previous_total));
    };
    const sub = (k: 'net_revenue' | 'gross_profit' | 'operating_profit' | 'net_profit', label: string, kind: DocRowKind = 'total'): DocRow => row(kind, label, d.subtotals[k], d.subtotals.previous?.[k]);
    section('revenue');
    section('contra_revenue');
    rows.push(sub('net_revenue', t('acc.is.netRevenue')));
    section('cost_of_services');
    rows.push(sub('gross_profit', t('acc.is.grossProfit')));
    section('operating_expense');
    rows.push(sub('operating_profit', t('acc.is.operatingProfit')));
    section('other_income');
    section('other_expense');
    rows.push(sub('net_profit', t('acc.is.netProfit')));
    return { columns, rows, checks: [], facts: [{ label: t('acc.is.netProfit'), value: d.net_profit, amount: true }] };
}

export function balanceDoc(d: BalanceData, c: DocCtx): ReportDoc {
    const { t } = c;
    const columns: DocCol[] = [{ key: 'name', label: t('acc.col.account'), width: 4 }, c2('amt', t('acc.col.amount'))];
    const rows: DocRow[] = [];
    const group = (label: string, g: BsGroup): void => {
        if (!g.accounts.length) return;
        rows.push({ kind: 'section', cells: [label, ''] });
        for (const a of g.accounts) rows.push({ kind: 'line', cells: [`${a.code}  ${a.name}`, a.amount], indent: 1, href: ledgerHref(a.account_id, c, true), linkCell: 0 });
        rows.push({ kind: 'subtotal', cells: [t('acc.is.totalOf', { name: label }), g.total] });
    };
    group(t('acc.bs.currentAssets'), d.assets.current);
    group(t('acc.bs.noncurrentAssets'), d.assets.noncurrent);
    rows.push({ kind: 'total', cells: [t('acc.bs.totalAssets'), d.assets.total] });
    group(t('acc.bs.currentLiabilities'), d.liabilities.current);
    group(t('acc.bs.noncurrentLiabilities'), d.liabilities.noncurrent);
    rows.push({ kind: 'total', cells: [t('acc.bs.totalLiabilities'), d.liabilities.total] });
    rows.push({ kind: 'section', cells: [t('acc.bs.equity'), ''] });
    for (const a of d.equity.accounts) rows.push({ kind: 'line', cells: [`${a.code}  ${a.name}`, a.amount], indent: 1, href: ledgerHref(a.account_id, c, true), linkCell: 0 });
    rows.push({ kind: 'line', cells: [t('acc.bs.earningsPrev'), d.equity.earnings_previous_years], indent: 1 });
    rows.push({ kind: 'line', cells: [t('acc.bs.earningsCurrent'), d.equity.earnings_current_year], indent: 1 });
    rows.push({ kind: 'total', cells: [t('acc.bs.totalEquity'), d.equity.total] });
    rows.push({ kind: 'total', cells: [t('acc.bs.totalLE'), d.liabilities_and_equity] });
    return { columns, rows, checks: [{ ok: d.balanced, label: d.balanced ? t('acc.check.bsOk') : t('acc.check.bsBad') }], facts: [] };
}

export function cashFlowDoc(d: CashFlowData, c: DocCtx): ReportDoc {
    const { t } = c;
    const columns: DocCol[] = [{ key: 'name', label: t('acc.col.account'), width: 4 }, c2('amt', t('acc.col.amount'))];
    const rows: DocRow[] = [];
    const group = (key: 'operating' | 'investing' | 'financing'): void => {
        const g = d[key];
        rows.push({ kind: 'section', cells: [t(`acc.cf.${key}` as MessageKey), ''] });
        if (!g.lines.length) rows.push({ kind: 'note', cells: [t('acc.cf.none'), ''], indent: 1 });
        for (const a of g.lines) rows.push({ kind: 'line', cells: [`${a.code}  ${a.name}`, a.amount], indent: 1, href: ledgerHref(a.account_id, c), linkCell: 0 });
        rows.push({ kind: 'subtotal', cells: [t('acc.cf.netOf', { name: t(`acc.cf.${key}` as MessageKey) }), g.total] });
    };
    group('operating');
    group('investing');
    group('financing');
    rows.push({ kind: 'total', cells: [t('acc.cf.netChange'), d.net_change] });
    rows.push({ kind: 'line', cells: [t('acc.cf.opening'), d.opening_cash], indent: 1 });
    rows.push({ kind: 'total', cells: [t('acc.cf.closing'), d.closing_cash] });
    return { columns, rows, checks: [{ ok: d.reconciles, label: d.reconciles ? t('acc.check.cfOk') : t('acc.check.cfBad') }], facts: [] };
}

export function equityDoc(d: EquityData, c: DocCtx): ReportDoc {
    const { t } = c;
    const columns: DocCol[] = [{ key: 'code', label: t('acc.col.code') }, { key: 'name', label: t('acc.col.account'), width: 3 }, c2('o', t('acc.col.opening')), c2('i', t('acc.col.increase')), c2('d', t('acc.col.decrease')), c2('c', t('acc.col.closing'))];
    const rows: DocRow[] = d.accounts.map((a) => ({ kind: 'line' as const, cells: [a.code, a.name, a.opening, a.increase, a.decrease, a.closing], href: ledgerHref(a.account_id, c), linkCell: 1 }));
    rows.push({ kind: 'line', cells: ['', t('acc.eq.retained'), d.earnings_brought_forward, '', '', d.earnings_brought_forward] });
    rows.push({ kind: 'line', cells: ['', t('acc.eq.profit'), '', d.profit_for_period, '', d.profit_for_period] });
    rows.push({ kind: 'total', cells: ['', t('acc.eq.total'), d.opening_equity, '', '', d.closing_equity] });
    return { columns, rows, checks: [], facts: [{ label: t('acc.eq.profit'), value: d.profit_for_period, amount: true }] };
}

export function ageingDoc(d: AgeingData, c: DocCtx, kind: 'receivables' | 'payables'): ReportDoc {
    const { t } = c;
    const b = (k: string): MessageKey => (k === 'not_due' ? 'acc.age.notDue' : k === 'over_90' ? 'acc.age.over90' : k === '1-30' ? 'acc.age.d30' : k === '31-60' ? 'acc.age.d60' : 'acc.age.d90');
    const columns: DocCol[] = [{ key: 'name', label: kind === 'receivables' ? t('acc.age.patient') : t('acc.age.supplier'), width: 3 }, ...d.buckets.map((k) => c2(k, t(b(k)))), c2('un', t('acc.age.unapplied')), c2('tot', t('acc.col.total'))];
    const rows: DocRow[] = [];
    for (const p of d.parties) {
        rows.push({ kind: 'line', cells: [p.mrn ? `${p.name} (${p.mrn})` : p.name, ...d.buckets.map((k) => String(p[k] ?? Z)), p.unapplied, p.total] });
        for (const doc of p.documents ?? []) {
            const cells = [`${doc.number ?? doc.type} · ${doc.due_date ? formatDate(doc.due_date) : ''}`, ...d.buckets.map((k) => (k === doc.bucket ? doc.open : '')), '', ''];
            rows.push({ kind: 'note', cells, indent: 1 });
        }
    }
    rows.push({ kind: 'total', cells: [t('acc.total'), ...d.buckets.map((k) => d.totals[k] ?? Z), d.totals.unapplied ?? Z, d.totals.total ?? Z] });
    const tie = Number(d.control_difference) === 0;
    return {
        columns, rows,
        checks: [{ ok: tie, label: tie ? t('acc.check.ageOk', { amount: fmt(d.control_balance) }) : t('acc.check.ageBad', { amount: fmt(d.control_difference) }) }],
        facts: [{ label: t('acc.age.control'), value: d.control_balance, amount: true }],
    };
}

export function dimensionDoc(d: DimData, c: DocCtx, dim: 'branch' | 'department'): ReportDoc {
    const { t } = c;
    const columns: DocCol[] = [{ key: 'name', label: dim === 'branch' ? t('acc.col.branch') : t('acc.col.department'), width: 3 }, c2('rev', t('acc.is.revenue')), c2('con', t('acc.is.contra_revenue')), c2('cos', t('acc.is.cost_of_services')),
        c2('gp', t('acc.is.grossProfit')), c2('opx', t('acc.is.operating_expense')), c2('oth', t('acc.pnl.other')), c2('np', t('acc.is.netProfit'))];
    const cells = (r: Omit<DimRow, 'id' | 'name'>, name: string): string[] => [name, r.revenue, r.contra_revenue, r.cost_of_services, r.gross_profit, r.operating_expense, (Number(r.other_income) - Number(r.other_expense)).toFixed(2), r.net_profit];
    const rows: DocRow[] = d.rows.map((r) => ({ kind: 'line' as const, cells: cells(r, r.name) }));
    rows.push({ kind: 'total', cells: cells(d.totals, t('acc.total')) });
    return { columns, rows, checks: [], facts: [{ label: t('acc.is.netProfit'), value: d.totals.net_profit, amount: true }] };
}

const ledgerRow = (r: LedgerRow, branchName: (id: string | undefined, code: string | undefined) => string): DocRow => ({
    kind: 'line', cells: [r.date, r.voucher, r.description ?? '', branchName(r.branch_id, r.branch), r.debit, r.credit, r.balance], href: `/books/journal?filter[voucher_number]=${encodeURIComponent(r.voucher)}`, linkCell: 1,
});

export function statementDoc(d: StatementData, c: DocCtx, branchName: (id: string | undefined, code: string | undefined) => string): ReportDoc {
    const { t } = c;
    const columns: DocCol[] = [{ key: 'date', label: t('acc.col.date'), width: 1.3, date: true }, { key: 'voucher', label: t('acc.col.voucher'), width: 2 }, { key: 'desc', label: t('acc.col.description'), width: 3.5 }, { key: 'branch', label: t('acc.col.branch'), width: 1.2 },
        c2('dr', t('acc.col.debit')), c2('cr', t('acc.col.credit')), c2('bal', t('acc.col.balance'))];
    const rows: DocRow[] = [{ kind: 'subtotal', cells: ['', '', t('acc.led.opening'), '', '', '', d.opening_balance] }];
    for (const r of d.rows) rows.push(ledgerRow(r, branchName));
    rows.push({ kind: 'total', cells: ['', '', t('acc.led.closing'), '', d.total_debit, d.total_credit, d.closing_balance] });
    return { columns, rows, checks: [], facts: [{ label: t('acc.led.closing'), value: d.closing_balance, amount: true }] };
}

export function generalLedgerDoc(d: GeneralLedgerData, c: DocCtx, branchName: (id: string | undefined, code: string | undefined) => string): ReportDoc {
    const { t } = c;
    const columns: DocCol[] = [{ key: 'date', label: t('acc.col.date'), width: 1.3, date: true }, { key: 'voucher', label: t('acc.col.voucher'), width: 2 }, { key: 'desc', label: t('acc.col.description'), width: 3.5 }, { key: 'branch', label: t('acc.col.branch'), width: 1.2 },
        c2('dr', t('acc.col.debit')), c2('cr', t('acc.col.credit')), c2('bal', t('acc.col.balance'))];
    const rows: DocRow[] = [];
    for (const a of d.accounts) {
        rows.push({ kind: 'section', cells: [`${a.account.code}  ${a.account.name}`, '', '', '', '', '', ''], href: ledgerHref(a.account.id, c), linkCell: 0 });
        rows.push({ kind: 'note', cells: ['', '', t('acc.led.opening'), '', '', '', a.opening_balance] });
        for (const r of a.rows) rows.push(ledgerRow(r, branchName));
        if (a.truncated) rows.push({ kind: 'note', cells: ['', '', t('acc.led.truncated', { shown: a.rows.length, total: a.total_lines }), '', '', '', ''] });
        rows.push({ kind: 'subtotal', cells: ['', '', t('acc.led.closing'), '', a.total_debit, a.total_credit, a.closing_balance] });
    }
    return { columns, rows, checks: [], facts: [] };
}

/** CSV rows: header then raw (unformatted) values, one line per document row. */
export function docCsv(doc: ReportDoc, preface: Array<Array<string>>): string[][] {
    const out: string[][] = [...preface, doc.columns.map((c) => c.label)];
    for (const r of doc.rows) out.push(r.cells.map((v, i) => (i === (r.linkCell ?? 0) && r.indent ? `${'  '.repeat(r.indent)}${v}` : v)));
    return out;
}
