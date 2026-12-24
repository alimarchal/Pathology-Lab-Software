import { useCallback, useMemo, useState, type ReactNode } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { BarChart3, CheckCircle2, Download, FileBarChart, RefreshCw, TriangleAlert } from 'lucide-react';
import { Amount, ErrorBox, FilterPanel, SkeletonBlock, type ActiveChip } from '@/components/books/kit';
import { PrintFooter, PrintHeader } from '@/components/print';
import { PrintButton } from '@/components/print/PrintButton';
import type { TablePdfRequest } from '@/components/print/usePrint';
import { Button, Card, Checkbox, EmptyState, IconButton, Select, Tabs } from '@/components/ui';
import { DateField } from '@/components/form';
import { ACC, downloadText, presetRange, toCsv, today, useApi, useBranches, type RangePreset } from '@/lib/accounting';
import { docCsv, type DocCtx, type DocRow, type ReportDoc } from '@/lib/accountingReports';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import type { SharedProps } from '@/types/shared';

export interface ReportFilterState {
    from: string;
    to: string;
    as_of: string;
    branch_id: string;
    department_id: string;
    compare: string;
    detail: string;
    include_zero: string;
}

const DEFAULTS = (): ReportFilterState => ({ ...presetRange('this_month'), as_of: today(), branch_id: 'all', department_id: '', compare: '', detail: '', include_zero: '' });

/** Filters live in the URL (shareable, survive reload): `?from=&to=&branch_id=...`. */
export function useUrlFilters(extraKeys: ReadonlyArray<string> = []): { values: ReportFilterState & Record<string, string>; set: (patch: Record<string, string>) => void; reset: (keys?: string[]) => void } {
    const defaults = useMemo(() => ({ ...DEFAULTS(), ...Object.fromEntries(extraKeys.map((k) => [k, ''])) }) as ReportFilterState & Record<string, string>, [extraKeys]);
    const read = useCallback(() => {
        const sp = new URLSearchParams(window.location.search);
        const out = { ...defaults };
        for (const k of Object.keys(defaults)) {
            const v = sp.get(k);
            if (v !== null) (out as Record<string, string>)[k] = v;
        }
        return out;
    }, [defaults]);
    const [values, setValues] = useState(read);
    const write = (next: Record<string, string>): void => {
        const sp = new URLSearchParams(window.location.search);
        for (const [k, v] of Object.entries(next)) {
            if (v === '' || v === (defaults as Record<string, string>)[k]) sp.delete(k);
            else sp.set(k, v);
        }
        const qs = sp.toString();
        window.history.replaceState(window.history.state, '', `${window.location.pathname}${qs ? `?${qs}` : ''}`);
    };
    const set = (patch: Record<string, string>): void => {
        const next = { ...values, ...patch };
        setValues(next);
        write(next);
    };
    const reset = (keys?: string[]): void => {
        const next = { ...values };
        for (const k of keys ?? Object.keys(defaults)) (next as Record<string, string>)[k] = (defaults as Record<string, string>)[k] ?? '';
        setValues(next);
        write(next);
    };
    return { values, set, reset };
}

export function useBranchLabel(): (branch: string) => string {
    const { t } = useI18n();
    const branches = useBranches();
    return (b: string) => (b === 'all' ? t('branch.all') : (branches.find((x) => x.id === b)?.name ?? b));
}

const PRESETS = ['this_month', 'last_month', 'this_quarter', 'fiscal_year', 'last_30'] as const satisfies ReadonlyArray<RangePreset>;

interface Dept {
    id: string;
    name: string;
}

/** Departments for the optional filter; a user without departments.view simply does not get the field. */
function useDepartments(enabled: boolean): Dept[] {
    const { data } = useApi<{ data: Dept[] }>(enabled ? '/admin/api/lookups/departments' : null, { limit: 100 });
    return data?.data ?? [];
}

export interface RunnerProps<T> {
    reportKey: string;
    title: string;
    mode: 'range' | 'asof';
    build: (data: T, ctx: DocCtx) => ReportDoc;
    flags?: { compare?: boolean; detail?: boolean; zero?: boolean; department?: boolean };
    filters: ReturnType<typeof useUrlFilters>;
    /** query params added to the request, e.g. account_id */
    extra?: Record<string, string | number>;
    /** wait with the request (e.g. no account picked yet) and show this */
    blocked?: ReactNode;
    /** shown above the filter row (what the report is about, e.g. the account) */
    lead?: ReactNode;
    /** optional picture of the same numbers, behind a toolbar button */
    chart?: (data: T) => ReactNode;
    footer?: (data: T) => ReactNode;
    fileBase?: string;
    emptyHint?: string;
}

/**
 * One runner for every financial report: hidden filter panel, chips, always-visible scope line, loading / error / empty states,
 * on-screen table, A4 print (repeating header, scope caption on every page, "Page X of Y"), CSV and exact-PDF export.
 */
export function ReportRunner<T>({ reportKey, title, mode, build, flags = {}, filters, extra = {}, blocked, lead, chart, footer, fileBase, emptyHint }: RunnerProps<T>) {
    const { t } = useI18n();
    const { can } = usePermission();
    const auth = usePage<SharedProps>().props.auth;
    const branches = useBranches();
    const branchLabel = useBranchLabel();
    const depts = useDepartments(Boolean(flags.department) && can('departments.view'));
    const { values: v, set, reset } = filters;
    const defaults = DEFAULTS();
    const [showChart, setShowChart] = useState(false);

    const params = useMemo(() => {
        const p: Record<string, string | number> = { branch_id: v.branch_id, ...extra };
        if (mode === 'range') {
            p.from = v.from;
            p.to = v.to;
        } else p.as_of = v.as_of;
        if (v.department_id) p.department_id = v.department_id;
        if (flags.compare && v.compare) p.compare = 1;
        if (flags.detail && v.detail) p.detail = 1;
        if (flags.zero && v.include_zero) p.include_zero = 1;
        return p;
    }, [v, mode, flags.compare, flags.detail, flags.zero, extra]);

    const { data, error, loading, reload } = useApi<T>(blocked ? null : `${ACC}/reports/${reportKey}`, params);

    const ctx: DocCtx = { t, from: v.from, to: v.to, asOf: v.as_of, branch: v.branch_id };
    const doc = useMemo(() => (data ? build(data, ctx) : null), [data, v.from, v.to, v.as_of, v.branch_id, t]); // eslint-disable-line react-hooks/exhaustive-deps

    const scope = mode === 'range' ? `${formatDate(v.from)} – ${formatDate(v.to)}` : t('acc.asOfDate', { date: formatDate(v.as_of) });
    const deptName = depts.find((d) => d.id === v.department_id)?.name;
    const matching = PRESETS.find((p) => {
        const r = presetRange(p);
        return r.from === v.from && r.to === v.to;
    });
    const chips: ActiveChip[] = [];
    if (mode === 'range' && !matching) chips.push({ key: 'range', label: t('acc.filter.period'), value: scope });
    if (mode === 'asof' && v.as_of !== defaults.as_of) chips.push({ key: 'as_of', label: t('acc.filter.asOf'), value: formatDate(v.as_of) });
    if (v.branch_id !== 'all') chips.push({ key: 'branch_id', label: t('acc.col.branch'), value: branchLabel(v.branch_id) });
    if (v.department_id) chips.push({ key: 'department_id', label: t('acc.col.department'), value: deptName ?? '…' });
    if (v.compare) chips.push({ key: 'compare', label: t('acc.filter.compare'), value: t('common.yes') });
    if (v.detail) chips.push({ key: 'detail', label: t('acc.filter.detail'), value: t('common.yes') });
    if (v.include_zero) chips.push({ key: 'include_zero', label: t('acc.filter.zero'), value: t('common.yes') });

    const removeChip = (key: string): void => {
        if (key === 'range') reset(['from', 'to']);
        else reset([key]);
    };
    const clearAll = (): void => {
        reset(['from', 'to', 'as_of', 'branch_id', 'department_id', 'compare', 'detail', 'include_zero']);
    };

    const pdf = (): TablePdfRequest => {
        const d = doc ?? { columns: [], rows: [], checks: [], facts: [] };
        return {
            title,
            filters: { [t('acc.filter.scope')]: scope, [t('acc.col.branch')]: branchLabel(v.branch_id), ...(deptName ? { [t('acc.col.department')]: deptName } : {}) },
            columns: d.columns.map((c) => ({ key: c.key, label: c.label, align: c.num ? 'right' : 'left', width: c.width ?? 1 })),
            rows: d.rows.map((r) => Object.fromEntries(d.columns.map((c, i) => [c.key, c.date && r.cells[i] ? formatDate(r.cells[i]) : (r.cells[i] ?? '')]))),
            orientation: d.columns.length > 6 ? 'L' : 'P',
        };
    };
    const exportCsv = (): void => {
        if (!doc) return;
        const preface = [[title], [auth?.company?.name ?? '', branchLabel(v.branch_id)], [scope], []];
        downloadText(`${fileBase ?? reportKey}-${mode === 'range' ? `${v.from}_${v.to}` : v.as_of}.csv`, toCsv(docCsv(doc, preface)));
    };

    const picture = chart && data ? chart(data) : null;
    const empty = doc !== null && doc.rows.length === 0;
    const caption = `${scope} · ${branchLabel(v.branch_id)}${deptName ? ` · ${deptName}` : ''}`;

    return (
        <>
            {lead ? <div className="no-print mb-4">{lead}</div> : null}
            <FilterPanel
                chips={chips}
                onRemove={removeChip}
                onClear={clearAll}
                caption={<bdi>{caption}</bdi>}
                quick={mode === 'range' ? (
                    <div role="group" aria-label={t('acc.filter.quick')} className="max-w-full whitespace-nowrap">
                        <Tabs<string> items={PRESETS.map((p) => ({ key: p, label: t(`acc.preset.${p}`) }))} value={matching ?? ''} onChange={(p) => set(presetRange(p as RangePreset))} />
                    </div>
                ) : undefined}
                actions={
                    <>
                        {picture ? <IconButton label={t('acc.chart.toggle')} aria-pressed={showChart} onClick={() => setShowChart((x) => !x)} icon={<BarChart3 className="size-4" aria-hidden />} className={cn('bg-surface text-ink shadow-sm', showChart && 'bg-accent-soft text-accent')} /> : null}
                        <IconButton label={t('acc.refresh')} onClick={reload} icon={<RefreshCw className={cn('size-4', loading && 'animate-spin')} aria-hidden />} className="bg-surface text-ink shadow-sm" />
                        <Button icon={<Download className="size-4" aria-hidden />} onClick={exportCsv} disabled={!doc || empty} data-testid="export-csv"><span className="max-sm:sr-only">{t('acc.exportCsv')}</span></Button>
                        <PrintButton title={`${title} - ${caption}`} columns={doc && doc.columns.filter((c) => c.num).length >= 5 ? 8 : doc?.columns.length} serverPdf={pdf} />
                    </>
                }
            >
                {mode === 'range' ? (
                    <>
                        <DateField label={t('acc.filter.from')} value={v.from} onChange={(x) => set({ from: x })} max={v.to} />
                        <DateField label={t('acc.filter.to')} value={v.to} onChange={(x) => set({ to: x })} min={v.from} />
                    </>
                ) : (
                    <DateField label={t('acc.filter.asOf')} value={v.as_of} onChange={(x) => set({ as_of: x })} />
                )}
                <Select label={t('acc.col.branch')} value={v.branch_id} onChange={(e) => set({ branch_id: e.target.value })} options={[{ value: 'all', label: t('branch.all') }, ...branches.map((b) => ({ value: b.id, label: b.name }))]} />
                {flags.department && depts.length ? <Select label={t('acc.col.department')} value={v.department_id} onChange={(e) => set({ department_id: e.target.value })} options={[{ value: '', label: t('acc.allDepartments') }, ...depts.map((d) => ({ value: d.id, label: d.name }))]} /> : null}
                {flags.compare ? <div className="flex items-end"><Checkbox label={t('acc.filter.compareLong')} checked={Boolean(v.compare)} onChange={(e) => set({ compare: e.target.checked ? '1' : '' })} /></div> : null}
                {flags.detail ? <div className="flex items-end"><Checkbox label={t('acc.filter.detailLong')} checked={Boolean(v.detail)} onChange={(e) => set({ detail: e.target.checked ? '1' : '' })} /></div> : null}
                {flags.zero ? <div className="flex items-end"><Checkbox label={t('acc.filter.zeroLong')} checked={Boolean(v.include_zero)} onChange={(e) => set({ include_zero: e.target.checked ? '1' : '' })} /></div> : null}
            </FilterPanel>

            <PrintHeader title={title} filters={[{ label: t('acc.filter.scope'), value: scope }, { label: t('acc.col.branch'), value: branchLabel(v.branch_id) }, ...(deptName ? [{ label: t('acc.col.department'), value: deptName }] : [])]} />

            {blocked ? (
                <Card>{blocked}</Card>
            ) : error ? (
                <ErrorBox error={error} onRetry={reload} />
            ) : !doc ? (
                <Card><SkeletonBlock rows={9} /></Card>
            ) : (
                <div className={cn('flex flex-col gap-4 transition-opacity', loading && 'opacity-60')} aria-busy={loading}>
                    {doc.checks.length || doc.facts.length ? (
                        <div className="no-print flex flex-wrap items-center gap-3">
                            {doc.checks.map((c) => (
                                <span key={c.label} role="status" className={cn('inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-[13px] font-medium', c.ok ? 'bg-success-soft text-success' : 'bg-danger-soft text-danger')} data-testid={c.ok ? 'check-ok' : 'check-bad'}>
                                    {c.ok ? <CheckCircle2 className="size-4" aria-hidden /> : <TriangleAlert className="size-4" aria-hidden />}
                                    {c.label}
                                </span>
                            ))}
                            {doc.facts.map((f) => (
                                <span key={f.label} className="text-[13px] text-ink-2">{f.label}: <span className="font-semibold text-ink">{f.amount ? <Amount value={f.value} brackets /> : f.value}</span></span>
                            ))}
                        </div>
                    ) : null}
                    {picture && showChart ? <div className="no-print">{picture}</div> : null}
                    {empty ? (
                        <Card><EmptyState icon={FileBarChart} title={t('acc.empty.report')} description={emptyHint ?? t('acc.empty.reportHint')} /></Card>
                    ) : (
                        <>
                            <DocTable doc={doc} caption={`${title} · ${caption}`} />
                            <PrintFooter />
                        </>
                    )}
                    {data && footer ? footer(data) : null}
                </div>
            )}
        </>
    );
}

function Cell({ row, i, num, date }: { row: DocRow; i: number; num: boolean; date?: boolean }) {
    const raw = date && row.cells[i] ? formatDate(row.cells[i]) : (row.cells[i] ?? '');
    if (num) return raw === '' ? null : <Amount value={raw} brackets dash={row.kind !== 'total' && row.kind !== 'subtotal'} />;
    const ind = row.indent && i === (row.linkCell ?? 0) ? { paddingInlineStart: `${row.indent * 20}px` } : undefined;
    if (row.href && i === (row.linkCell ?? 0)) {
        return <Link href={row.href} style={ind} className="text-accent hover:underline print:text-black print:no-underline">{raw}</Link>;
    }
    return <span style={ind}>{raw}</span>;
}

/** The one table behind every report: screen, A4 print and (via the same document) CSV / PDF. */
export function DocTable({ doc, caption }: { doc: ReportDoc; caption: string }) {
    // the first free-text column takes the slack on paper so account names stay on one line and the figures stay tight
    const main = doc.columns.find((c) => !c.num && c.key !== 'code' && !c.date)?.key;
    return (
        <div className="relative overflow-x-auto rounded-2xl bg-surface shadow-sm print:overflow-visible print:rounded-none print:shadow-none" data-testid="report-table">
            <table className="print-table w-full min-w-[520px] border-collapse text-[14px] print:min-w-0">
                <caption className="sr-only">{caption}</caption>
                <thead>
                    <tr className="hidden print:table-row">
                        <th colSpan={doc.columns.length} className="text-start text-[8.5pt] font-normal">{caption}</th>
                    </tr>
                    <tr className="border-b border-line text-xs font-medium tracking-wide text-ink-3">
                        {doc.columns.map((c) => (
                            <th key={c.key} scope="col" className={cn('px-4 py-2.5 font-medium whitespace-nowrap print:px-1.5 print:py-1.5', c.key !== 'code' && !c.date && 'print:whitespace-normal', c.num ? 'num text-end' : 'text-start', c.key === main && 'print:w-full')}>{c.label}</th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {doc.rows.map((r, ri) => (
                        <tr
                            key={ri}
                            className={cn(
                                'border-b border-line last:border-0',
                                r.kind === 'section' && 'bg-[var(--hover)] font-semibold text-ink',
                                r.kind === 'subtotal' && 'font-semibold text-ink print:border-t-[1.5pt] print:border-black',
                                r.kind === 'total' && 'tot bg-[var(--hover)] font-bold text-ink',
                                r.kind === 'note' && 'text-[13px] text-ink-3',
                                r.kind === 'line' && 'text-ink',
                            )}
                        >
                            {doc.columns.map((c, i) => (
                                <td key={c.key} className={cn('px-4 py-2 print:px-1.5 print:py-1', c.num ? 'num text-end whitespace-nowrap' : 'text-start', (c.key === 'code' || c.date) && 'whitespace-nowrap', r.kind === 'section' && 'pt-3')}>
                                    <Cell row={r} i={i} num={Boolean(c.num)} date={c.date} />
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
