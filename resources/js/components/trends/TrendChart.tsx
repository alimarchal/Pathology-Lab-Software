import { useId } from 'react';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';

export interface TrendPoint { date: string; numeric: number | null; value: string | null; flag: string | null; unit?: string | null; order_no?: string | null }

const W = 480;
const H = 260;
const PAD = { l: 44, r: 14, t: 16, b: 38 };

const colour = (flag: string | null) => (flag?.startsWith('critical') ? 'var(--danger)' : flag && flag !== 'normal' ? 'var(--warning)' : 'var(--success)');

/**
 * One parameter over time: reference band shaded, line through the values, one dot per result coloured by its flag (green in range, amber outside,
 * red critical), the newest dot larger. Time is proportional on the x axis. A real table under the chart carries the same numbers for screen readers and print.
 */
export function TrendChart({ name, unit, points, low, high }: { name: string; unit?: string | null; points: TrendPoint[]; low: number | null; high: number | null }) {
    const { t } = useI18n();
    const uid = useId();
    const pts = points.filter((p) => p.numeric !== null) as Array<TrendPoint & { numeric: number }>;
    if (pts.length < 2) return <p className="text-[14px] text-ink-3" data-testid="trend-empty">{t('tr.needTwo')}</p>;

    const times = pts.map((p) => new Date(p.date).getTime());
    const first = pts[0] as TrendPoint & { numeric: number };
    const lastPt = pts[pts.length - 1] as TrendPoint & { numeric: number };
    const t0 = Math.min(...times);
    const t1 = Math.max(...times);
    const vals = [...pts.map((p) => p.numeric), ...(low !== null ? [low] : []), ...(high !== null ? [high] : [])];
    const lo = Math.min(...vals);
    const hi = Math.max(...vals);
    const pad = hi - lo > 0 ? (hi - lo) * 0.12 : Math.max(Math.abs(hi) * 0.1, 1);
    const y0 = lo - pad;
    const y1 = hi + pad;
    const x = (ts: number) => PAD.l + (t1 === t0 ? 0.5 : (ts - t0) / (t1 - t0)) * (W - PAD.l - PAD.r);
    const y = (v: number) => H - PAD.b - ((v - y0) / (y1 - y0)) * (H - PAD.t - PAD.b);
    const bandTop = high !== null ? y(high) : PAD.t;
    const bandBottom = low !== null ? y(low) : H - PAD.b;
    const line = pts.map((p, i) => `${x(times[i] ?? t0).toFixed(1)},${y(p.numeric).toFixed(1)}`).join(' ');
    const ticks = [y0 + pad, (y0 + y1) / 2, y1 - pad];

    return (
        <figure className="m-0" data-testid="trend-chart">
            <svg viewBox={`0 0 ${W} ${H}`} role="img" aria-labelledby={`${uid}-t`} className="block h-auto w-full max-w-full">
                <title id={`${uid}-t`}>{t('tr.chartLabel', { name, n: pts.length })}</title>
                {(low !== null || high !== null) ? <rect x={PAD.l} y={bandTop} width={W - PAD.l - PAD.r} height={Math.max(2, bandBottom - bandTop)} className="fill-success-soft" /> : null}
                {ticks.map((v) => (
                    <g key={v}>
                        <line x1={PAD.l} x2={W - PAD.r} y1={y(v)} y2={y(v)} className="stroke-line" strokeWidth="1" />
                        <text x={PAD.l - 6} y={y(v) + 4} textAnchor="end" fontSize="14" className="fill-ink-3">{Number(v.toFixed(2))}</text>
                    </g>
                ))}
                <polyline points={line} fill="none" className="stroke-ink-2" strokeWidth="2.5" strokeLinejoin="round" strokeLinecap="round" />
                {pts.map((p, i) => {
                    const last = i === pts.length - 1;
                    return <circle key={p.date + i} cx={x(times[i] ?? t0)} cy={y(p.numeric)} r={last ? 8 : 5.5} fill={colour(p.flag)} className="stroke-surface" strokeWidth={last ? 2.5 : 1.5} />;
                })}
                <text x={PAD.l} y={H - 12} fontSize="14" className="fill-ink-3">{formatDate(first.date)}</text>
                <text x={W - PAD.r} y={H - 12} textAnchor="end" fontSize="14" className="fill-ink-3">{formatDate(lastPt.date)}</text>
            </svg>
            <figcaption className="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-[12px] text-ink-3">
                <span className="inline-flex items-center gap-1.5"><i className="inline-block size-2.5 rounded-full bg-success" aria-hidden />{t('tr.legend.normal')}</span>
                <span className="inline-flex items-center gap-1.5"><i className="inline-block size-2.5 rounded-full bg-warning" aria-hidden />{t('tr.legend.outside')}</span>
                <span className="inline-flex items-center gap-1.5"><i className="inline-block size-2.5 rounded-full bg-danger" aria-hidden />{t('tr.legend.critical')}</span>
                {(low !== null || high !== null) ? <span className="inline-flex items-center gap-1.5"><i className="inline-block h-2.5 w-4 rounded-sm bg-success-soft ring-1 ring-line" aria-hidden />{t('tr.legend.range')}</span> : null}
                {unit ? <span className="ltr-iso">{unit}</span> : null}
            </figcaption>
            <table className="mt-3 w-full text-[13px]">
                <caption className="sr-only">{t('tr.tableLabel', { name })}</caption>
                <thead><tr className="text-start text-ink-3"><th className="py-1 pe-3 text-start font-medium">{t('tr.col.date')}</th><th className="py-1 text-start font-medium">{t('tr.col.value')}</th></tr></thead>
                <tbody className="divide-y divide-line">
                    {[...pts].reverse().map((p, i) => (
                        <tr key={p.date + i}><td className="py-1 pe-3 text-ink-2">{formatDate(p.date)}</td><td className="py-1 font-medium text-ink"><span className="ltr-iso">{p.value ?? p.numeric}</span> {p.flag && p.flag !== 'normal' ? <span className="text-[12px] font-normal text-ink-3">({t(`tr.flag.${p.flag.startsWith('critical') ? 'critical' : p.flag === 'low' ? 'low' : p.flag === 'high' ? 'high' : 'other'}` as 'tr.flag.low')})</span> : null}</td></tr>
                    ))}
                </tbody>
            </table>
        </figure>
    );
}
