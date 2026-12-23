import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { Download } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Amount } from '@/components/books/kit';
import { DataList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { DateField } from '@/components/form';
import { Badge, Card, Select, buttonClass, type Tone } from '@/components/ui';
import { fmt } from '@/lib/accounting';
import { api, buildUrl, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { listController } from '@/lib/listController';
import { DATE_PRESETS, matchPreset, presetDates, useUrlState, type DatePreset } from '@/lib/urlState';

interface Column {
    key: string;
    label: string;
    type: 'text' | 'int' | 'money' | 'pct' | 'date' | 'datetime' | 'minutes' | 'status';
    sum: boolean;
}

interface ReportDef {
    key: string;
    group: string;
    title: string;
    money: boolean;
    summary: boolean;
    filters: string[];
    columns: Column[];
}

type Cell = string | number | null;
type Cells = Record<string, Cell>;
interface Row { id: string; total: boolean; cells: Cells }

interface Result {
    key: string;
    rows: Cells[];
    totals: Cells;
    truncated: boolean;
    source: 'live' | 'summary' | 'mixed';
    covered: { from: string; to: string } | null;
    refreshed_at: string | null;
    breakdown: Array<{ key: string; amount: string }>;
    range: { from: string; to: string; tz: string };
}

interface Props {
    report: ReportDef;
    branches: Array<{ id: string; name: string }>;
    departments: Array<{ id: string; name: string }>;
    screen_rows: number;
    export_rows: number;
}

const STATUS_TONE: Record<string, Tone> = { open: 'warning', closed: 'success', expired: 'danger', out: 'danger', low: 'warning', expiring: 'warning', yes: 'warning', no: 'neutral', pending: 'warning', collected: 'accent', in_progress: 'accent', sample_collected: 'accent', resulted: 'accent', verified: 'accent' };
const NUMERIC: ReadonlyArray<Column['type']> = ['money', 'int', 'pct', 'minutes'];
const FILTER_KEYS = ['branch', 'department', 'party', 'overdue', 'live'] as const;
/** Day by day reports where the shape of the period says more than the rows: the measure to draw. */
const CHART: Record<string, string> = { 'volume-trend': 'tests', 'daily-collection': 'net' };

type T = (k: MessageKey, p?: Record<string, string | number>) => string;

function minutes(v: number, t: T): string {
    const abs = Math.abs(v);
    const d = Math.floor(abs / 1440);
    const h = Math.floor((abs % 1440) / 60);
    const m = Math.round(abs % 60);
    return d > 0 ? t('mis.dur.dhm', { d, h, m }) : h > 0 ? t('mis.dur.hm', { h, m }) : t('mis.dur.m', { m });
}

function text(c: Column, x: Cell | undefined, t: T): string {
    if (x === null || x === undefined || x === '') return '';
    switch (c.type) {
        case 'money': return fmt(x);
        case 'int': return Number(x).toLocaleString('en-GB');
        case 'pct': return `${Number(x).toFixed(1)}%`;
        case 'date': return formatDate(String(x));
        case 'datetime': return formatDate(String(x), true);
        case 'minutes': return minutes(Number(x), t);
        case 'status': return ['', '—', '-'].includes(String(x)) ? '-' : t(`mis.st.${String(x)}` as MessageKey);
        default: return String(x);
    }
}

function show(c: Column, row: Row, t: T): ReactNode {
    const x = row.cells[c.key];
    if (x === null || x === undefined || x === '') return row.total ? null : <span className="text-ink-3">—</span>;
    if (c.type === 'money') return <Amount value={String(x)} dash strong={row.total} />;
    if (c.type === 'status' && !row.total) return <Badge tone={STATUS_TONE[String(x)] ?? 'neutral'}>{text(c, x, t)}</Badge>;
    if (c.type === 'text' || row.total) return <span className={row.total ? 'font-semibold' : undefined}>{c.type === 'text' || c.type === 'status' ? String(x) : <bdi>{text(c, x, t)}</bdi>}</span>;
    return <bdi dir={['int', 'pct'].includes(c.type) ? 'ltr' : undefined} className="whitespace-nowrap tabular-nums">{text(c, x, t)}</bdi>;
}

/** One bar per day, oldest first. The numbers are in the table below, so the drawing carries only a short text alternative. */
function DayBars({ rows, measure, label, format }: { rows: Cells[]; measure: string; label: string; format: (v: number) => string }) {
    const days = useMemo(() => {
        const by = new Map<string, number>();
        for (const r of rows) by.set(String(r.day), (by.get(String(r.day)) ?? 0) + Number(r[measure] ?? 0));
        const known = [...by.keys()].sort();
        const last = known[known.length - 1];
        const out: Array<[string, number]> = [];
        // a day without a row is a zero, not a gap that disappears
        for (let d = known[0]; d && last && d <= last; ) {
            out.push([d, by.get(d) ?? 0]);
            const next = new Date(`${d}T00:00:00Z`);
            next.setUTCDate(next.getUTCDate() + 1);
            d = next.toISOString().slice(0, 10);
        }
        return out;
    }, [rows, measure]);
    if (days.length < 3) return null;
    const max = Math.max(1, ...days.map(([, v]) => v));
    const best = days.reduce((a, b) => (b[1] > a[1] ? b : a));
    return (
        <Card className="no-print mb-4 px-4 py-4 sm:px-6" data-testid="mis-chart">
            <p className="text-[13px] font-medium text-ink-2">{label}</p>
            <div role="img" aria-label={`${label}. ${caption(best, format)}`} dir="ltr" className="mt-3 flex h-20 items-end gap-px border-b border-line sm:gap-1">
                {days.map(([d, v]) => <span key={d} title={`${formatDate(d)}: ${format(v)}`} className="min-w-0 flex-1 rounded-t-[3px] bg-accent-solid/80 hover:bg-accent-solid" style={{ height: `${Math.max(v > 0 ? 2 : 0, (v / max) * 100)}%` }} />)}
            </div>
            <div dir="ltr" className="mt-1.5 flex justify-between text-[12px] text-ink-3"><span>{formatDate(days[0]![0])}</span><span>{formatDate(days[days.length - 1]![0])}</span></div>
        </Card>
    );
}
const caption = ([d, v]: [string, number], format: (v: number) => string): string => `${formatDate(d)}: ${format(v)}`;

export default function MisReport({ report, branches, departments, screen_rows, export_rows }: Props) {
    const { t } = useI18n();
    const has = (k: string): boolean => report.filters.includes(k);
    // stock is "as it is now", dues are "as on a day"; every other report covers a period
    const mode = has('days') ? 'window' : report.key === 'outstanding-dues' ? 'asOf' : 'period';
    const { values: v, set } = useUrlState({ ...presetDates('last_30'), branch: '', department: '', party: '', overdue: '', live: '', days: '60', sort: '' });
    const [custom, setCustom] = useState(false);
    const [res, setRes] = useState<Result | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [tick, setTick] = useState(0);
    const abort = useRef<AbortController | null>(null);

    const { from, to, branch, department, party, overdue, live, days, sort } = v;
    const allowed = report.filters.join(',');
    const params = useMemo(() => {
        const on = (k: string, x: string): string | undefined => (allowed.split(',').includes(k) && x !== '' ? x : undefined);
        return {
            from: mode === 'asOf' ? to : from, to,
            branch_ids: branch || undefined, department_id: on('department', department), party: party === 'all' ? undefined : on('party', party),
            overdue: on('overdue', overdue), live: on('live', live), days: on('days', days),
        };
    }, [allowed, mode, from, to, branch, department, party, overdue, live, days]);

    useEffect(() => {
        abort.current?.abort();
        const ac = new AbortController();
        abort.current = ac;
        setLoading(true);
        setError(null);
        api.get<{ data: Result }>(`/mis/${report.key}/data`, params, ac.signal)
            .then((r) => {
                setRes(r.data);
                setLoading(false);
            })
            .catch((e: unknown) => {
                if (e instanceof DOMException && e.name === 'AbortError') return;
                setError(e instanceof HttpError ? e.message : t('common.loadError'));
                setLoading(false);
            });
        return () => ac.abort();
    }, [params, tick, report.key, t]);

    const list = useMemo(() => {
        const current = { branch, department, party: party === 'all' ? '' : party, overdue, live };
        const query = { filters: Object.fromEntries(Object.entries(current).filter(([, x]) => x !== '')), sort: sort || null, page: 1, perPage: null, include: [] };
        return listController(query, loading, (next) => set({ ...Object.fromEntries(FILTER_KEYS.map((k) => [k, next.filters[k] ?? ''])), sort: next.sort ?? '' }), () => setTick((n) => n + 1));
    }, [branch, department, party, overdue, live, sort, loading, set]);

    const rows = useMemo<Row[]>(() => {
        if (!res || res.rows.length === 0) return [];
        const out = res.rows.map((cells, i): Row => ({ id: String(i), total: false, cells }));
        const by = report.columns.find((c) => c.key === sort.replace(/^-/, ''));
        if (by) {
            const dir = sort.startsWith('-') ? -1 : 1;
            out.sort((a, b) => {
                const x = a.cells[by.key] ?? null;
                const y = b.cells[by.key] ?? null;
                if (x === null || y === null) return x === y ? 0 : x === null ? 1 : -1;
                return dir * (NUMERIC.includes(by.type) ? Number(x) - Number(y) : String(x).localeCompare(String(y)));
            });
        }
        const summed = report.columns.some((c) => res.totals[c.key] !== null && res.totals[c.key] !== undefined);
        return summed ? [...out, { id: 'total', total: true, cells: res.totals }] : out;
    }, [res, sort, report.columns]);

    const badge = report.columns.find((c) => c.type === 'status') ?? report.columns.filter((c) => c.type === 'money' && c.sum).pop();
    const columns: DataListColumn<Row>[] = report.columns.map((c, i) => ({
        key: c.key,
        header: t(`mis.c.${c.key}` as MessageKey),
        sortKey: c.key,
        align: NUMERIC.includes(c.type) ? 'end' : 'start',
        required: i === 0,
        card: i === 0 ? 'title' : c.key === badge?.key ? 'badge' : i === 1 && !NUMERIC.includes(c.type) ? 'subtitle' : 'meta',
        cell: (r) => (r.total && i === 0 ? <span className="font-semibold">{t('mis.total')}</span> : show(c, r, t)),
        value: (r) => (r.total && i === 0 ? t('mis.total') : text(c, r.cells[c.key], t)),
    }));

    const opts = (xs: Array<{ id: string; name: string }>) => xs.map((x) => ({ value: x.id, label: x.name }));
    const filters: FilterDef[] = [
        ...(has('branch') && branches.length > 1 ? [{ key: 'branch', type: 'select' as const, label: t('mis.branch'), options: opts(branches) }] : []),
        ...(has('department') ? [{ key: 'department', type: 'select' as const, label: t('mis.department'), options: opts(departments) }] : []),
        ...(has('party') ? [{ key: 'party', type: 'select' as const, label: t('mis.party'), options: [{ value: 'patient', label: t('mis.party.patient') }, { value: 'corporate', label: t('mis.party.corporate') }] }] : []),
        ...(has('overdue') ? [{ key: 'overdue', type: 'select' as const, label: t('mis.status'), options: [{ value: '1', label: t('mis.overdueOnly') }] }] : []),
        ...(has('live') ? [{ key: 'live', type: 'boolean' as const, label: t('mis.liveOnly') }] : []),
    ];

    const title = t(`mis.r.${report.key}.title` as MessageKey);
    const scope = mode === 'window' ? t('mis.daysN', { n: days }) : mode === 'asOf' ? `${t('mis.asOf')} ${formatDate(to)}` : `${formatDate(from)} – ${formatDate(to)}`;
    const preset = custom ? null : matchPreset(from, to);
    const measure = CHART[report.key];
    const measured = report.columns.find((c) => c.key === measure);
    const source = !res || !report.summary ? '' : res.source === 'summary' ? t('mis.src.summary', { at: res.refreshed_at ? formatDate(res.refreshed_at, true) : '' })
        : res.source === 'mixed' ? t('mis.src.mixed', { from: res.covered ? formatDate(res.covered.from) : '', to: res.covered ? formatDate(res.covered.to) : '' }) : t('mis.src.live');

    return (
        <AppLayout
            title={title}
            subtitle={<span data-testid="mis-scope">{scope}</span>}
            actions={
                <>
                    {mode === 'period' ? (
                        <Inline label={t('mis.period')} value={preset ?? 'custom'} testid="mis-period"
                            onChange={(x) => { setCustom(x === 'custom'); if (x !== 'custom') set(presetDates(x as DatePreset)); }}
                            options={[...DATE_PRESETS.map((p) => ({ value: p, label: t(`mis.preset.${p}` as MessageKey) })), { value: 'custom', label: t('mis.preset.custom') }]} />
                    ) : null}
                    {mode === 'window' ? <Inline label={t('mis.days')} value={days} testid="mis-days" onChange={(x) => set({ days: x })} options={['30', '60', '90', '180'].map((d) => ({ value: d, label: t('mis.daysN', { n: d }) }))} /> : null}
                    {mode === 'asOf' ? <input type="date" aria-label={t('mis.asOf')} title={t('mis.asOf')} value={to} onChange={(e) => { if (e.target.value) set({ to: e.target.value }); }} className="h-9 rounded-[10px] bg-surface px-3 text-sm text-ink shadow-sm" /> : null}
                    <a href={buildUrl(`/mis/${report.key}/export`, params)} data-testid="mis-export" className={buttonClass()} title={t('mis.exportHint', { n: export_rows })}>
                        <Download className="size-4" aria-hidden />{t('mis.export')}
                    </a>
                </>
            }
        >
            {mode === 'period' && preset === null ? (
                <div className="no-print mb-4 grid max-w-md grid-cols-2 gap-3">
                    <DateField label={t('filters.from')} value={from} onChange={(x) => { if (x) set({ from: x }); }} max={to} />
                    <DateField label={t('filters.to')} value={to} onChange={(x) => { if (x) set({ to: x }); }} min={from} />
                </div>
            ) : null}
            {res && !error && measure && measured ? <DayBars rows={res.rows} measure={measure} label={t('mis.perDay', { name: t(`mis.c.${measure}` as MessageKey) })} format={(x) => text(measured, x, t)} /> : null}

            <DataList<Row>
                id={`mis-${report.key}`}
                title={`${title} · ${scope}`}
                list={list}
                rows={rows}
                meta={null}
                rowKey={(r) => r.id}
                columns={columns}
                filters={filters}
                quickKey={has('party') ? 'party' : has('overdue') ? 'overdue' : undefined}
                error={error}
                emptyTitle={t('mis.empty')}
                emptyDescription={mode === 'window' ? undefined : t('mis.emptyHint')}
            />

            {res && !error && res.rows.length > 0 ? (
                <div className="no-print mt-3 flex flex-wrap items-center gap-x-6 gap-y-1 px-1 text-[13px] text-ink-3">
                    <p data-testid="mis-count">{t('mis.rows', { n: res.rows.length })}</p>
                    {res.breakdown.length > 0 ? (
                        <ul className="flex flex-wrap gap-x-4 gap-y-1" data-testid="mis-breakdown">
                            {res.breakdown.map((b) => <li key={b.key}>{t(`mis.st.${b.key}` as MessageKey)} <Amount value={b.amount} className="text-ink" /></li>)}
                        </ul>
                    ) : null}
                    {source ? <p data-testid="mis-source" data-source={res.source} className="sm:ms-auto">{source}</p> : null}
                </div>
            ) : null}
            {res?.truncated ? <p className="mt-3 rounded-xl bg-warning-soft px-4 py-2.5 text-[13px] text-ink" role="status" data-testid="mis-truncated">{t('mis.truncated', { n: screen_rows })}</p> : null}
        </AppLayout>
    );
}

/** The one choice every report has (its period), kept beside the title. */
function Inline({ label, value, onChange, options, testid }: { label: string; value: string; onChange: (v: string) => void; options: Array<{ value: string; label: string }>; testid: string }) {
    return (
        <div className="[&_label]:sr-only">
            <Select label={label} value={value} onChange={(e) => onChange(e.target.value)} options={options} className="h-9! min-w-40" data-testid={testid} />
        </div>
    );
}
