import { useState, type KeyboardEvent } from 'react';
import { niceMax } from '@/components/dashboard/format';
import { useElementWidth } from '@/components/dashboard/useElementWidth';
import { useI18n } from '@/lib/i18n';

export interface Series {
    key: string;
    label: string;
    values: number[];
    color: string;
}

interface Props {
    /** Axis labels and the longer form shown in the tooltip. */
    labels: string[];
    titles: string[];
    series: Series[];
    /** Accessible name; ChartFrame offers the same data as a table. */
    label: string;
    /** Axis ticks (short) and tooltip values (full). */
    axis: (n: number) => string;
    format: (n: number) => string;
    height?: number;
}

/** Grouped bars per day or month. Drawn at real size, mirrored in RTL, tooltip by pointer, touch or arrow keys. */
export function BarChart({ labels, titles, series, label, axis, format, height = 210 }: Props) {
    const rtl = useI18n().dir === 'rtl';
    const [ref, width] = useElementWidth<HTMLDivElement>();
    const [active, setActive] = useState<number | null>(null);
    const n = labels.length;
    const gutter = 48;
    const top = 12;
    const bottom = 24;
    const edge = 12;   // room for half of the last date label
    const plotW = Math.max(40, width - gutter - edge);
    const plotH = height - top - bottom;
    const max = niceMax(Math.max(0, ...series.flatMap((s) => s.values)));
    const slot = plotW / n;
    const gap = 2;
    const group = Math.min(slot * 0.78, 16 * series.length + gap);
    const bar = Math.max(2, (group - (series.length - 1) * gap) / series.length);
    const left = rtl ? edge : gutter;
    const cx = (i: number) => left + (rtl ? n - 1 - i : i) * slot + slot / 2;
    const y = (v: number) => top + plotH - (v / max) * plotH;
    const every = Math.max(1, Math.ceil(n / Math.max(2, Math.floor(plotW / 52))));

    const onKey = (e: KeyboardEvent<SVGSVGElement>) => {
        const step = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
        if (step !== 0) {
            e.preventDefault();
            const dir = rtl ? -step : step;
            setActive((a) => Math.max(0, Math.min(n - 1, a === null ? n - 1 : a + dir)));
        } else if (e.key === 'Escape') setActive(null);
    };

    return (
        <div ref={ref} className="relative" dir="ltr">
            <svg width={width} height={height} role="img" aria-label={label} tabIndex={0} onPointerLeave={() => setActive(null)} onBlur={() => setActive(null)} onKeyDown={onKey} className="block touch-pan-y overflow-visible rounded-lg outline-none focus-visible:outline-2 focus-visible:outline-accent">
                {[0, 0.5, 1].map((f) => (
                    <g key={f}>
                        <line x1={left} x2={left + plotW} y1={y(f * max)} y2={y(f * max)} stroke="var(--viz-grid)" />
                        <text x={rtl ? width - 2 : gutter - 8} y={y(f * max) + 4} textAnchor="end" fontSize="11" fill="var(--viz-ink)" className="tabular-nums">{axis(f * max)}</text>
                    </g>
                ))}
                {labels.map((l, i) => (
                    <g key={i} onPointerEnter={() => setActive(i)} onPointerDown={() => setActive(i)}>
                        <rect x={cx(i) - slot / 2} y={top} width={slot} height={plotH + bottom} fill={active === i ? 'var(--viz-grid)' : 'transparent'} rx={4} />
                        {series.map((s, k) => {
                            const v = s.values[i] ?? 0;
                            const h = v > 0 ? Math.max(2, (v / max) * plotH) : 0;
                            return <rect key={s.key} x={cx(i) - group / 2 + (rtl ? series.length - 1 - k : k) * (bar + gap)} y={top + plotH - h} width={bar} height={h} rx={Math.min(3, bar / 2)} fill={s.color} />;
                        })}
                        {(n - 1 - i) % every === 0 ? <text x={cx(i)} y={height - 6} textAnchor="middle" fontSize="11" fill="var(--viz-ink)">{l}</text> : null}
                    </g>
                ))}
            </svg>
            {active !== null ? (
                <div role="status" dir={rtl ? 'rtl' : 'ltr'} className="pointer-events-none absolute top-0 z-10 min-w-32 -translate-x-1/2 rounded-xl bg-surface px-3 py-2 text-[12px] shadow-md" style={{ left: Math.max(76, Math.min(width - 76, cx(active))) }}>
                    <p className="font-semibold text-ink">{titles[active]}</p>
                    {series.map((s) => (
                        <p key={s.key} className="flex items-center gap-1.5 whitespace-nowrap text-ink-2">
                            <span className="size-2 rounded-full" style={{ background: s.color }} aria-hidden />
                            {s.label}
                            <span className="ltr-iso ms-auto ps-3 font-semibold text-ink tabular-nums">{format(s.values[active] ?? 0)}</span>
                        </p>
                    ))}
                </div>
            ) : null}
        </div>
    );
}
