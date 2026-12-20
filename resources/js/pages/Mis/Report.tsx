import { useEffect, useMemo, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import { ArrowLeft, BarChart3, Download, RefreshCw } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Amount, ErrorBox, FilterPanel, SkeletonBlock, type ActiveChip } from '@/components/books/kit';
import { DateField } from '@/components/form';
import { PrintFooter, PrintHeader } from '@/components/print';
import { PrintButton } from '@/components/print/PrintButton';
import { Badge, Button, Card, EmptyState, Select, type Tone } from '@/components/ui';
import { api, buildUrl, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';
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

interface Result {
    key: string;
    rows: Array<Record<string, Cell>>;
    totals: Record<string, Cell>;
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

function minutes(v: number, t: (k: MessageKey, p?: Record<string, string | number>) => string): string {
    const abs = Math.abs(v);
    const d = Math.floor(abs / 1440);
    const h = Math.floor((abs % 1440) / 60);
    const m = Math.round(abs % 60);
    return d > 0 ? t('mis.dur.dhm', { d, h, m }) : h > 0 ? t('mis.dur.hm', { h, m }) : t('mis.dur.m', { m });
}

export default function MisReport({ report, branches, departments, screen_rows, export_rows }: Props) {
    const { t } = useI18n();
    const f = report.filters;
    const defaults = { ...presetDates('last_30'), branch: '', department: '', party: 'all', overdue: '', live: '', days: '60' };
    const { values: v, set, reset } = useUrlState(defaults);
    const [res, setRes] = useState<Result | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<HttpError | null>(null);
    const [tick, setTick] = useState(0);
    const abort = useRef<AbortController | null>(null);

    const params = useMemo(
        () => ({
            from: v.from,
            to: v.to,
            branch_ids: v.branch || undefined,
            department_id: f.includes('department') ? v.department || undefined : undefined,
            party: f.includes('party') && v.party !== 'all' ? v.party : undefined,
            overdue: f.includes('overdue') && v.overdue ? 1 : undefined,
            live: f.includes('live') && v.live ? 1 : undefined,
            days: f.includes('days') ? v.days : undefined,
        }),
        [v, f],
    );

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
                setError(e instanceof HttpError ? e : new HttpError(0, t('common.loadError')));
                setLoading(false);
            });
        return () => ac.abort();
    }, [params, tick, report.key, t]);

    const title = t(`mis.r.${report.key}.title` as MessageKey);
    const caption = `${formatDate(v.from)} – ${formatDate(v.to)}`;
    const preset = matchPreset(v.from, v.to);
    const branchName = branches.find((b) => b.id === v.branch)?.name;
    const chips: ActiveChip[] = [];
    if (v.from !== defaults.from || v.to !== defaults.to) chips.push({ key: 'range', label: t('mis.period'), value: caption });
    if (v.branch) chips.push({ key: 'branch', label: t('mis.branch'), value: branchName ?? '…' });
    if (v.department) chips.push({ key: 'department', label: t('mis.department'), value: departments.find((d) => d.id === v.department)?.name ?? '…' });
    if (f.includes('party') && v.party !== 'all') chips.push({ key: 'party', label: t('mis.party'), value: t(`mis.party.${v.party}` as MessageKey) });
    if (v.overdue) chips.push({ key: 'overdue', label: t('mis.status'), value: t('mis.overdueOnly') });
    if (v.live) chips.push({ key: 'live', label: t('mis.source'), value: t('mis.liveOnly') });
    if (f.includes('days') && v.days !== defaults.days) chips.push({ key: 'days', label: t('mis.days'), value: v.days });

    const remove = (key: string): void => (key === 'range' ? reset(['from', 'to']) : reset([key as 'branch']));
    const csvHref = buildUrl(`/mis/${report.key}/export`, params);
    const colLabel = (c: Column): string => t(`mis.c.${c.key}` as MessageKey);

    const cell = (c: Column, row: Record<string, Cell>): React.ReactNode => {
        const x = row[c.key];
        if (x === null || x === undefined || x === '') return <span className="text-ink-3">—</span>;
        switch (c.type) {
            case 'money':
                return <Amount value={String(x)} dash />;
            case 'int':
                return <bdi dir="ltr" className="tabular-nums">{Number(x).toLocaleString()}</bdi>;
            case 'pct':
                return <bdi dir="ltr" className="tabular-nums">{Number(x).toFixed(1)}%</bdi>;
            case 'date':
                return <bdi dir="ltr" className="whitespace-nowrap">{formatDate(String(x))}</bdi>;
            case 'datetime':
                return <bdi dir="ltr" className="whitespace-nowrap">{formatDate(String(x), true)}</bdi>;
            case 'minutes':
                return <bdi className="tabular-nums whitespace-nowrap">{minutes(Number(x), t)}</bdi>;
            case 'status': {
                const s = String(x);
                const key = `mis.st.${s}` as MessageKey;
                return <Badge tone={STATUS_TONE[s] ?? 'neutral'}>{t(key)}</Badge>;
            }
            default:
                return String(x);
        }
    };

    const total = (c: Column, i: number): React.ReactNode => {
        if (i === 0) return t('mis.total');
        const x = res?.totals[c.key];
        if (x === null || x === undefined) return null;
        return c.type === 'money' ? <Amount value={String(x)} dash strong /> : c.type === 'pct' ? <bdi dir="ltr" className="font-semibold tabular-nums">{Number(x).toFixed(1)}%</bdi> : <bdi dir="ltr" className="font-semibold tabular-nums">{Number(x).toLocaleString()}</bdi>;
    };

    const numeric = (c: Column): boolean => ['money', 'int', 'pct', 'minutes'].includes(c.type);
    const sourceText = res
        ? res.source === 'summary'
            ? t('mis.src.summary', { at: res.refreshed_at ? formatDate(res.refreshed_at, true) : '' })
            : res.source === 'mixed'
              ? t('mis.src.mixed', { from: res.covered ? formatDate(res.covered.from) : '', to: res.covered ? formatDate(res.covered.to) : '' })
              : t('mis.src.live')
        : '';

    return (
        <AppLayout title={title} wide>
            <div className="mb-4 flex flex-col gap-1 print:hidden">
                <Link href="/mis" className="no-print focus-ring inline-flex w-fit items-center gap-1 rounded-md text-[13px] text-ink-2 hover:text-ink" data-testid="mis-back">
                    <ArrowLeft className="size-3.5 rtl:rotate-180" aria-hidden />{t('mis.title')}
                </Link>
                <h1 className="text-xl font-semibold text-ink" data-testid="mis-title">{title}</h1>
                <p className="max-w-3xl text-[14px] text-ink-2">{t(`mis.r.${report.key}.desc` as MessageKey)}</p>
            </div>
            <FilterPanel
                chips={chips}
                onRemove={remove}
                onClear={() => reset()}
                caption={<>{t('acc.scope')}: <bdi>{caption}</bdi>{branchName ? <> · {branchName}</> : null}</>}
                actions={
                    <>
                        <Button icon={<RefreshCw className="size-4" aria-hidden />} onClick={() => setTick((n) => n + 1)} aria-label={t('acc.refresh')} title={t('acc.refresh')} />
                        <a href={csvHref} data-testid="mis-export" className="inline-flex h-9 items-center gap-2 rounded-[10px] bg-surface px-4 text-sm font-medium text-ink shadow-sm hover:bg-hover" title={t('mis.exportHint', { n: export_rows })}>
                            <Download className="size-4" aria-hidden /><span className="max-sm:sr-only">{t('acc.exportCsv')}</span>
                        </a>
                        <PrintButton title={`${title} - ${caption}`} columns={Math.min(report.columns.length, 8)} />
                    </>
                }
            >
                <Select label={t('acc.filter.quick')} value={preset ?? 'custom'} onChange={(e) => { if (e.target.value !== 'custom') set(presetDates(e.target.value as DatePreset)); }} options={[...DATE_PRESETS.map((p) => ({ value: p, label: t(`mis.preset.${p}` as MessageKey) })), { value: 'custom', label: t('acc.preset.custom') }]} />
                <DateField label={t('acc.filter.from')} value={v.from} onChange={(x) => set({ from: x })} max={v.to} />
                <DateField label={t('acc.filter.to')} value={v.to} onChange={(x) => set({ to: x })} min={v.from} />
                {f.includes('branch') && branches.length > 1 ? <Select label={t('mis.branch')} value={v.branch} onChange={(e) => set({ branch: e.target.value })} options={[{ value: '', label: t('branch.all') }, ...branches.map((b) => ({ value: b.id, label: b.name }))]} /> : null}
                {f.includes('department') ? <Select label={t('mis.department')} value={v.department} onChange={(e) => set({ department: e.target.value })} options={[{ value: '', label: t('mis.allDepartments') }, ...departments.map((d) => ({ value: d.id, label: d.name }))]} /> : null}
                {f.includes('party') ? <Select label={t('mis.party')} value={v.party} onChange={(e) => set({ party: e.target.value })} options={[{ value: 'all', label: t('mis.party.all') }, { value: 'patient', label: t('mis.party.patient') }, { value: 'corporate', label: t('mis.party.corporate') }]} /> : null}
                {f.includes('overdue') ? <Select label={t('mis.status')} value={v.overdue} onChange={(e) => set({ overdue: e.target.value })} options={[{ value: '', label: t('mis.allOpen') }, { value: '1', label: t('mis.overdueOnly') }]} /> : null}
                {f.includes('days') ? <Select label={t('mis.days')} value={v.days} onChange={(e) => set({ days: e.target.value })} options={['30', '60', '90', '180'].map((d) => ({ value: d, label: t('mis.daysN', { n: d }) }))} /> : null}
                {f.includes('live') ? <Select label={t('mis.source')} value={v.live} onChange={(e) => set({ live: e.target.value })} options={[{ value: '', label: t('mis.autoSource') }, { value: '1', label: t('mis.liveOnly') }]} /> : null}
            </FilterPanel>

            <PrintHeader title={title} filters={[{ label: t('mis.period'), value: caption }, ...chips.filter((c) => c.key !== 'range').map((c) => ({ label: c.label, value: c.value }))]} />

            {error ? (
                <ErrorBox error={error} onRetry={() => setTick((n) => n + 1)} />
            ) : loading || !res ? (
                <Card><SkeletonBlock rows={8} /></Card>
            ) : res.rows.length === 0 ? (
                <Card><EmptyState icon={BarChart3} title={t('mis.empty')} description={t('mis.emptyHint')} /></Card>
            ) : (
                <div className="flex flex-col gap-3">
                    {res.breakdown.length > 0 ? (
                        <ul className="flex flex-wrap gap-2" data-testid="mis-breakdown">
                            {res.breakdown.map((b) => (
                                <li key={b.key} className="rounded-xl bg-surface px-3 py-2 text-[13px] shadow-sm">
                                    <span className="text-ink-3">{t(`mis.st.${b.key}` as MessageKey)}</span> <Amount value={b.amount} strong />
                                </li>
                            ))}
                        </ul>
                    ) : null}
                    <div className="relative overflow-x-auto rounded-2xl bg-surface shadow-sm print:overflow-visible print:rounded-none print:shadow-none" data-testid="mis-table">
                        <table className="print-table w-full min-w-[640px] border-collapse text-[14px] print:min-w-0">
                            <caption className="sr-only">{`${title} · ${caption}`}</caption>
                            <thead>
                                <tr className="border-b border-line text-[12px] tracking-wide text-ink-3 uppercase">
                                    {report.columns.map((c) => (
                                        <th key={c.key} scope="col" className={`px-3 py-3 font-semibold whitespace-nowrap print:px-1 print:text-[10px] print:whitespace-normal ${numeric(c) ? 'text-end' : 'text-start'}`}>{colLabel(c)}</th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {res.rows.map((r, i) => (
                                    <tr key={i} className="border-b border-line align-top last:border-0" data-testid="mis-row">
                                        {report.columns.map((c) => (
                                            <td key={c.key} className={`px-3 py-2.5 print:px-1 print:text-[11px] ${numeric(c) ? 'text-end' : 'text-start'} ${c.type === 'text' ? 'text-ink' : 'text-ink-2'}`}>{cell(c, r)}</td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot>
                                <tr className="border-t-2 border-line bg-hover/60 font-semibold" data-testid="mis-totals">
                                    {report.columns.map((c, i) => (
                                        <td key={c.key} className={`px-3 py-2.5 print:px-1.5 ${numeric(c) ? 'text-end' : 'text-start'}`}>{total(c, i)}</td>
                                    ))}
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    <div className="flex flex-wrap items-center justify-between gap-2 text-[13px] text-ink-3">
                        <p data-testid="mis-count">{t('mis.rows', { n: res.rows.length })}</p>
                        {report.summary ? <p data-testid="mis-source" data-source={res.source}>{sourceText}</p> : null}
                    </div>
                    {res.truncated ? <p className="rounded-xl bg-warning/10 px-3 py-2 text-[13px] text-ink" role="status" data-testid="mis-truncated">{t('mis.truncated', { n: screen_rows })}</p> : null}
                </div>
            )}
            <PrintFooter />
        </AppLayout>
    );
}
