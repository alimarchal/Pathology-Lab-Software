import { useId, useMemo, useRef, useState, type ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { AlertOctagon, AlertTriangle, ArrowUpRight, Table2, BarChart3 } from 'lucide-react';
import { Button } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';
import { useElementWidth } from '@/components/dashboard/useElementWidth';

/** Card around a chart: title, optional legend, "Show as table" toggle (a table view is part of the accessibility contract). */
export function ChartFrame({ title, subtitle, legend, table, children, className, href }: { title: string; subtitle?: string; legend?: ReactNode; table: ReactNode; children: ReactNode; className?: string; href?: string }) {
    const { t } = useI18n();
    const [asTable, setAsTable] = useState(false);
    const id = useId();
    return (
        <figure className={cn('min-w-0 rounded-2xl bg-surface p-5 shadow-sm', className)} aria-labelledby={`${id}-t`}>
            <figcaption className="mb-3 flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                    <h3 id={`${id}-t`} className="text-[15px] font-semibold text-ink">{title}</h3>
                    {subtitle ? <p className="text-[13px] text-ink-3">{subtitle}</p> : null}
                </div>
                <div className="no-print flex items-center gap-2">
                    {legend}
                    {href ? <Link href={href} aria-label={`${t('nd.dash.openList')}: ${title}`} title={t('nd.dash.openList')} className="grid size-8 place-items-center rounded-lg text-ink-3 hover:bg-hover hover:text-ink"><ArrowUpRight className="size-4 rtl:-scale-x-100" aria-hidden /></Link> : null}
                    <Button size="sm" variant="ghost" aria-pressed={asTable} icon={asTable ? <BarChart3 className="size-4" aria-hidden /> : <Table2 className="size-4" aria-hidden />} onClick={() => setAsTable((v) => !v)}>{asTable ? t('ad.chart.showChart') : t('ad.chart.showTable')}</Button>
                </div>
            </figcaption>
            {asTable ? <div className="max-h-80 overflow-y-auto">{table}</div> : children}
        </figure>
    );
}

export function Legend({ items }: { items: Array<{ label: string; color: string; dashed?: boolean }> }) {
    return (
        <ul className="flex flex-wrap items-center gap-x-4 gap-y-1 text-[13px] text-ink-2">
            {items.map((i) => (
                <li key={i.label} className="inline-flex items-center gap-1.5">
                    <svg width="18" height="8" aria-hidden><line x1="0" y1="4" x2="18" y2="4" stroke={i.color} strokeWidth="2.5" strokeLinecap="round" strokeDasharray={i.dashed ? '4 3' : undefined} /></svg>
                    {i.label}
                </li>
            ))}
        </ul>
    );
}

export function DataTable({ head, rows }: { head: string[]; rows: Array<Array<string | number>> }) {
    return (
        <table className="w-full text-start text-sm">
            <thead><tr>{head.map((h, i) => <th key={h} scope="col" className={cn('sticky top-0 bg-surface py-1.5 text-[13px] font-medium text-ink-3', i === 0 ? 'text-start' : 'text-end')}>{h}</th>)}</tr></thead>
            <tbody>{rows.map((r, i) => <tr key={i} className="border-t border-[var(--border)]">{r.map((c, k) => <td key={k} className={cn('py-1.5 tabular-nums', k === 0 ? 'text-start' : 'text-end')}>{c}</td>)}</tr>)}</tbody>
        </table>
    );
}

const niceMax = (v: number) => {
    if (v <= 0) return 1;
    const p = 10 ** Math.floor(Math.log10(v));
    const n = v / p;
    return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 5 ? 5 : 10) * p;
};

interface Pt { label: string; value: number; compare?: number }

/** Line/area chart of one measure over days with an optional dashed previous-period line. One y axis, hover crosshair + tooltip, keyboard stepping. */
export function TrendChart({ points, format, color = 'var(--viz-1)', compareColor, compareLabel, name, height = 220 }: { points: Pt[]; format: (v: number) => string; color?: string; compareColor?: string; compareLabel?: string; name: string; height?: number }) {
    const [hover, setHover] = useState<number | null>(null);
    const ref = useRef<SVGSVGElement>(null);
    const [box, W] = useElementWidth<HTMLDivElement>(640);
    const pad = { l: 8, r: 8, t: 18, b: 24 };
    const vals = points.flatMap((p) => [p.value, p.compare ?? 0]);
    const max = niceMax(Math.max(...vals, 0));
    const x = (i: number) => pad.l + (points.length <= 1 ? 0 : (i / (points.length - 1)) * (W - pad.l - pad.r));
    const y = (v: number) => pad.t + (1 - v / max) * (height - pad.t - pad.b);
    const line = (get: (p: Pt) => number | undefined) => points.map((p, i) => { const v = get(p); return v === undefined ? null : `${x(i).toFixed(1)},${y(v).toFixed(1)}`; }).filter(Boolean).join(' ');
    const area = `${pad.l},${height - pad.b} ${line((p) => p.value)} ${x(points.length - 1).toFixed(1)},${height - pad.b}`;
    const ticks = [0, 0.5, 1].map((f) => f * max);
    const labelEvery = Math.max(1, Math.ceil(points.length / Math.max(2, Math.floor(W / 90))));
    const onMove = (clientX: number) => {
        const r = ref.current?.getBoundingClientRect();
        if (!r || points.length === 0) return;
        const rel = (clientX - r.left) / r.width;
        setHover(Math.max(0, Math.min(points.length - 1, Math.round(((rel * W - pad.l) / (W - pad.l - pad.r)) * (points.length - 1)))));
    };
    const h = hover !== null ? points[hover] : null;
    return (
        <div ref={box} className="relative min-w-0">
            <svg ref={ref} viewBox={`0 0 ${W} ${height}`} className="block h-auto w-full" role="img" aria-label={`${name}: ${points.map((p) => `${p.label} ${format(p.value)}`).slice(-7).join(', ')}`} tabIndex={0}
                onMouseMove={(e) => onMove(e.clientX)} onMouseLeave={() => setHover(null)} onFocus={() => setHover((v) => v ?? points.length - 1)} onBlur={() => setHover(null)}
                onKeyDown={(e) => { if (e.key === 'ArrowLeft') { e.preventDefault(); setHover((v) => Math.max(0, (v ?? points.length) - 1)); } if (e.key === 'ArrowRight') { e.preventDefault(); setHover((v) => Math.min(points.length - 1, (v ?? -1) + 1)); } }}>
                {ticks.map((tk) => <g key={tk}><line x1={pad.l} x2={W - pad.r} y1={y(tk)} y2={y(tk)} stroke="var(--viz-grid)" strokeWidth="1" /><text x={pad.l + 2} y={y(tk) - 3} fontSize="11" fill="var(--viz-ink)">{format(tk)}</text></g>)}
                <polygon points={area} fill={color} opacity="0.1" />
                {compareLabel ? <polyline points={line((p) => p.compare)} fill="none" stroke={compareColor ?? 'var(--viz-ink)'} strokeWidth="2" strokeDasharray={compareColor ? undefined : '5 4'} strokeLinecap="round" strokeLinejoin="round" /> : null}
                <polyline points={line((p) => p.value)} fill="none" stroke={color} strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round" />
                {points.map((p, i) => (i % labelEvery === 0 || i === points.length - 1) ? <text key={i} x={x(i)} y={height - 6} fontSize="11" textAnchor={i === 0 ? 'start' : i === points.length - 1 ? 'end' : 'middle'} fill="var(--viz-ink)">{p.label}</text> : null)}
                {h && hover !== null ? <g><line x1={x(hover)} x2={x(hover)} y1={pad.t} y2={height - pad.b} stroke="var(--viz-ink)" strokeWidth="1" opacity="0.5" /><circle cx={x(hover)} cy={y(h.value)} r="5" fill={color} stroke="var(--surface)" strokeWidth="2" /></g> : null}
            </svg>
            {h ? <div className="pointer-events-none absolute top-0 z-10 rounded-lg bg-[var(--ink)] px-2.5 py-1.5 text-[12px] text-[var(--surface)] shadow-lg" style={{ left: `${Math.min(80, Math.max(0, (x(hover!) / W) * 100 - 8))}%` }} role="status">
                <div className="font-medium">{h.label}</div><div className="tabular-nums">{name}: {format(h.value)}</div>{h.compare !== undefined && compareLabel ? <div className="tabular-nums opacity-80">{compareLabel}: {format(h.compare)}</div> : null}
            </div> : null}
        </div>
    );
}

/** Horizontal bars with the value written at the bar end (direct labels, no legend needed for one measure). */
export function BarList({ rows, format, color = 'var(--viz-1)', max }: { rows: Array<{ label: string; value: number; note?: string }>; format: (v: number) => string; color?: string; max?: number }) {
    const m = (max ?? Math.max(...rows.map((r) => r.value), 0)) || 1;
    return (
        <ul className="flex flex-col gap-2.5">
            {rows.map((r) => (
                <li key={r.label} className="grid grid-cols-[minmax(0,9rem)_1fr_auto] items-center gap-3 text-sm sm:grid-cols-[minmax(0,12rem)_1fr_auto]">
                    <span className="truncate text-ink-2" title={r.label}>{r.label}</span>
                    <span className="h-3 overflow-hidden rounded-r-md bg-active"><span className="block h-full rounded-r-md" style={{ width: `${Math.max(2, (r.value / m) * 100)}%`, background: color }} /></span>
                    <span className="min-w-16 text-end font-medium tabular-nums text-ink">{format(r.value)}{r.note ? <span className="ms-1 text-[12px] font-normal text-ink-3">{r.note}</span> : null}</span>
                </li>
            ))}
        </ul>
    );
}

export interface LjPoint { run_id: string; at: string; value: number; z: number; status: string; rule: string | null }

/** Levey-Jennings: values against mean and +/-1/2/3 SD. Out-of-control points get a distinct SHAPE and label as well as a colour. */
export function LeveyJennings({ points, mean, sd, unit, dateLabel }: { points: LjPoint[]; mean: number; sd: number; unit?: string; dateLabel: (iso: string) => string }) {
    const { t } = useI18n();
    const [hover, setHover] = useState<number | null>(null);
    const W = 760;
    const H = 300;
    const pad = { l: 44, r: 52, t: 12, b: 28 };
    const span = 3.4 * (sd || 1);
    const lo = mean - span;
    const hi = mean + span;
    const y = (v: number) => pad.t + (1 - (Math.max(lo, Math.min(hi, v)) - lo) / (hi - lo)) * (H - pad.t - pad.b);
    const x = (i: number) => pad.l + (points.length <= 1 ? (W - pad.l - pad.r) / 2 : (i / (points.length - 1)) * (W - pad.l - pad.r));
    const lines = [-3, -2, -1, 0, 1, 2, 3];
    const path = useMemo(() => points.map((p, i) => `${x(i).toFixed(1)},${y(p.value).toFixed(1)}`).join(' '), [points, mean, sd]); // eslint-disable-line react-hooks/exhaustive-deps
    const h = hover !== null ? points[hover] : null;
    const fmt = (v: number) => String(Math.round(v * 1000) / 1000);
    return (
        <div className="relative">
            <svg viewBox={`0 0 ${W} ${H}`} className="block h-auto w-full" role="img" aria-label={t('ad.qc.chartLabel', { n: points.length, mean: fmt(mean), sd: fmt(sd) })}>
                {[[-3, -2], [2, 3]].map(([a, b]) => <rect key={`${a}`} x={pad.l} width={W - pad.l - pad.r} y={y(mean + b! * sd)} height={Math.abs(y(mean + a! * sd) - y(mean + b! * sd))} fill="var(--danger)" opacity="0.07" />)}
                {lines.map((k) => <g key={k}><line x1={pad.l} x2={W - pad.r} y1={y(mean + k * sd)} y2={y(mean + k * sd)} stroke={k === 0 ? 'var(--viz-ink)' : 'var(--viz-grid)'} strokeWidth={k === 0 ? 1.5 : 1} strokeDasharray={Math.abs(k) === 3 ? '2 3' : undefined} />
                    <text x={W - pad.r + 6} y={y(mean + k * sd) + 4} fontSize="11" fill="var(--viz-ink)">{k === 0 ? t('ad.qc.mean') : `${k > 0 ? '+' : ''}${k} SD`}</text>
                    {k % 2 === 0 || k === 0 ? <text x={pad.l - 6} y={y(mean + k * sd) + 4} fontSize="11" textAnchor="end" fill="var(--viz-ink)">{fmt(mean + k * sd)}</text> : null}</g>)}
                <polyline points={path} fill="none" stroke="var(--viz-1)" strokeWidth="2" strokeLinejoin="round" />
                {points.map((p, i) => {
                    const cx = x(i); const cy = y(p.value);
                    const fail = p.status === 'fail'; const warn = p.status === 'warning';
                    return (
                        <g key={p.run_id + i} tabIndex={0} role="img" aria-label={`${dateLabel(p.at)}: ${fmt(p.value)}, z ${p.z.toFixed(2)}, ${t(`ad.qc.st.${p.status}` as never)}${p.rule ? ` (${p.rule})` : ''}`} onMouseEnter={() => setHover(i)} onMouseLeave={() => setHover(null)} onFocus={() => setHover(i)} onBlur={() => setHover(null)}>
                            <circle cx={cx} cy={cy} r="14" fill="transparent" />
                            {fail ? <rect x={cx - 5.5} y={cy - 5.5} width="11" height="11" transform={`rotate(45 ${cx} ${cy})`} fill="var(--danger)" stroke="var(--surface)" strokeWidth="2" />
                                : warn ? <polygon points={`${cx},${cy - 7} ${cx + 7},${cy + 5} ${cx - 7},${cy + 5}`} fill="var(--warning)" stroke="var(--surface)" strokeWidth="2" />
                                    : <circle cx={cx} cy={cy} r="4.5" fill="var(--viz-1)" stroke="var(--surface)" strokeWidth="2" />}
                        </g>
                    );
                })}
                {points.length > 0 ? [0, points.length - 1].map((i) => <text key={i} x={x(i)} y={H - 8} fontSize="11" textAnchor={i === 0 ? 'start' : 'end'} fill="var(--viz-ink)">{dateLabel(points[i]!.at)}</text>) : null}
            </svg>
            {h ? <div role="status" className="pointer-events-none absolute top-1 start-12 z-10 rounded-lg bg-[var(--ink)] px-2.5 py-1.5 text-[12px] text-[var(--surface)] shadow-lg"><div className="font-medium">{dateLabel(h.at)}</div><div className="tabular-nums">{fmt(h.value)} {unit} · z {h.z.toFixed(2)}</div><div>{t(`ad.qc.st.${h.status}` as never)}{h.rule ? ` · ${h.rule.replace('_', '-')}` : ''}</div></div> : null}
            <ul className="mt-2 flex flex-wrap items-center gap-x-5 gap-y-1 text-[13px] text-ink-2" aria-label={t('ad.chart.legend')}>
                <li className="inline-flex items-center gap-1.5"><svg width="12" height="12" aria-hidden><circle cx="6" cy="6" r="4.5" fill="var(--viz-1)" /></svg>{t('ad.qc.st.pass')}</li>
                <li className="inline-flex items-center gap-1.5"><AlertTriangle className="size-3.5 text-warning" aria-hidden />{t('ad.qc.st.warning')}</li>
                <li className="inline-flex items-center gap-1.5"><AlertOctagon className="size-3.5 text-danger" aria-hidden />{t('ad.qc.st.fail')}</li>
            </ul>
        </div>
    );
}
