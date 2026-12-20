import { useEffect, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

export const VIZ = ['var(--viz-1)', 'var(--viz-2)', 'var(--viz-3)', 'var(--viz-4)', 'var(--viz-5)', 'var(--viz-6)'] as const;
export const vizColor = (i: number): string => VIZ[i % VIZ.length] ?? 'var(--viz-1)';

/** Width of a chart's box (px), so the SVG viewBox matches it 1:1 and axis text keeps its real size on a phone. */
export function useBoxWidth(fallback = 640): [React.RefObject<HTMLDivElement | null>, number] {
    const box = useRef<HTMLDivElement>(null);
    const [w, setW] = useState(fallback);
    useEffect(() => {
        const el = box.current;
        if (!el) return;
        const set = () => setW(Math.max(260, Math.round(el.getBoundingClientRect().width)) || fallback);
        set();
        const ro = new ResizeObserver(set);
        ro.observe(el);
        return () => ro.disconnect();
    }, [fallback]);
    return [box, w];
}

export interface Slice { label: string; value: number; color?: string; href?: string }

/** Vertical bars with a hover/focus tooltip. One measure, so no legend; the max is written on the axis. */
export function ColumnChart({ points, name, format, color = 'var(--viz-3)', height = 200 }: { points: Array<{ label: string; value: number }>; name: string; format: (v: number) => string; color?: string; height?: number }) {
    const [hover, setHover] = useState<number | null>(null);
    const [box, W] = useBoxWidth();
    const pad = { l: 8, r: 8, t: 20, b: 24 };
    const max = Math.max(...points.map((p) => p.value), 1);
    const slot = (W - pad.l - pad.r) / Math.max(points.length, 1);
    const bw = Math.max(2, Math.min(28, slot * 0.68));
    const h = (v: number) => (v / max) * (height - pad.t - pad.b);
    const every = Math.max(1, Math.ceil(points.length / Math.max(2, Math.floor(W / 80))));
    const hv = hover !== null ? points[hover] : null;
    return (
        <div ref={box} className="relative min-w-0">
            <svg viewBox={`0 0 ${W} ${height}`} className="block h-auto w-full" role="img" aria-label={`${name}: ${points.slice(-7).map((p) => `${p.label} ${format(p.value)}`).join(', ')}`} tabIndex={0}
                onMouseLeave={() => setHover(null)} onFocus={() => setHover((v) => v ?? points.length - 1)} onBlur={() => setHover(null)}
                onKeyDown={(e) => { if (e.key === 'ArrowLeft') { e.preventDefault(); setHover((v) => Math.max(0, (v ?? points.length) - 1)); } if (e.key === 'ArrowRight') { e.preventDefault(); setHover((v) => Math.min(points.length - 1, (v ?? -1) + 1)); } }}>
                <line x1={pad.l} x2={W - pad.r} y1={height - pad.b} y2={height - pad.b} stroke="var(--viz-grid)" />
                <line x1={pad.l} x2={W - pad.r} y1={pad.t} y2={pad.t} stroke="var(--viz-grid)" strokeDasharray="3 4" />
                <text x={pad.l + 2} y={pad.t - 5} fontSize="11" fill="var(--viz-ink)">{format(max)}</text>
                {points.map((p, i) => {
                    const cx = pad.l + slot * i + slot / 2;
                    return (
                        <g key={`${p.label}-${i}`} onMouseEnter={() => setHover(i)}>
                            <rect x={pad.l + slot * i} y={pad.t} width={slot} height={height - pad.t - pad.b} fill="transparent" />
                            <rect x={cx - bw / 2} y={height - pad.b - h(p.value)} width={bw} height={Math.max(p.value > 0 ? 2 : 0, h(p.value))} rx="3" fill={color} opacity={hover === null || hover === i ? 1 : 0.45} />
                            {i % every === 0 ? <text x={cx} y={height - 6} fontSize="11" textAnchor="middle" fill="var(--viz-ink)">{p.label}</text> : null}
                        </g>
                    );
                })}
            </svg>
            {hv ? <div role="status" className="pointer-events-none absolute top-0 end-0 z-10 rounded-lg bg-[var(--ink)] px-2.5 py-1.5 text-[12px] text-[var(--surface)] shadow-lg"><div className="font-medium">{hv.label}</div><div className="tabular-nums">{name}: {format(hv.value)}</div></div> : null}
        </div>
    );
}

interface Arc { s: Slice; from: number; to: number; i: number }

function arcPath(cx: number, cy: number, r: number, r0: number, a0: number, a1: number): string {
    const p = (rad: number, a: number) => `${(cx + rad * Math.sin(a)).toFixed(2)} ${(cy - rad * Math.cos(a)).toFixed(2)}`;
    const large = a1 - a0 > Math.PI ? 1 : 0;
    return `M ${p(r, a0)} A ${r} ${r} 0 ${large} 1 ${p(r, a1)} L ${p(r0, a1)} A ${r0} ${r0} 0 ${large} 0 ${p(r0, a0)} Z`;
}

/** Donut with the total in the middle and a legend that doubles as the labels (value and share). Hover or focus a row to isolate a slice. */
export function Donut({ slices, total, totalLabel, format, compact }: { slices: Slice[]; total?: string; totalLabel: string; format: (v: number) => string; compact?: (v: number) => string }) {
    const { t } = useI18n();
    const [active, setActive] = useState<number | null>(null);
    const sum = slices.reduce((a, s) => a + s.value, 0);
    const arcs: Arc[] = [];
    let acc = 0;
    slices.forEach((s, i) => { if (s.value > 0) { const span = (s.value / (sum || 1)) * Math.PI * 2; arcs.push({ s, from: acc, to: acc + Math.min(span, Math.PI * 2 - 0.0001), i }); acc += span; } });
    const col = (i: number) => slices[i]?.color ?? vizColor(i);
    return (
        <div className="flex min-w-0 flex-wrap items-center gap-x-6 gap-y-3">
            <svg viewBox="0 0 140 140" className="size-[148px] max-w-full shrink-0" role="img" aria-label={`${totalLabel}: ${total ?? format(sum)}. ${slices.map((s) => `${s.label} ${format(s.value)}`).join(', ')}`}>
                {arcs.map((a) => <path key={a.i} d={arcPath(70, 70, 64, 42, a.from, a.to)} fill={col(a.i)} opacity={active === null || active === a.i ? 1 : 0.35} stroke="var(--surface)" strokeWidth="1.5" onMouseEnter={() => setActive(a.i)} onMouseLeave={() => setActive(null)} />)}
                {arcs.length === 0 ? <circle cx="70" cy="70" r="53" fill="none" stroke="var(--viz-grid)" strokeWidth="22" /> : null}
                <text x="70" y="68" textAnchor="middle" fontSize="17" fontWeight="600" fill="var(--ink)" className="tabular-nums">{active !== null ? (compact ?? format)(slices[active]?.value ?? 0) : (total ?? (compact ?? format)(sum))}</text>
                <text x="70" y="85" textAnchor="middle" fontSize="10.5" fill="var(--viz-ink)">{active !== null ? `${Math.round(((slices[active]?.value ?? 0) / (sum || 1)) * 100)}% ${t('nd.dash.share')}` : totalLabel}</text>
            </svg>
            <ul className="grid min-w-0 flex-1 basis-[10rem] grid-cols-[minmax(0,1fr)] gap-1 text-[13px]">
                {slices.map((s, i) => {
                    const row = (
                        <>
                            <span className="size-2.5 shrink-0 rounded-[3px]" style={{ background: col(i) }} aria-hidden />
                            <span className="min-w-0 flex-1 truncate text-ink-2" title={s.label}>{s.label}</span>
                            <span className="shrink-0 font-medium tabular-nums text-ink">{format(s.value)}</span>
                            <span className="w-9 shrink-0 text-end tabular-nums text-ink-3">{Math.round((s.value / (sum || 1)) * 100)}%</span>
                        </>
                    );
                    const cls = cn('flex min-w-0 items-center gap-2 rounded-md px-1.5 py-1', active === i && 'bg-active');
                    return (
                        <li key={s.label} className="min-w-0" onMouseEnter={() => setActive(i)} onMouseLeave={() => setActive(null)}>
                            {s.href ? <Link href={s.href} className={cn(cls, 'hover:bg-hover')} onFocus={() => setActive(i)} onBlur={() => setActive(null)}>{row}</Link> : <div className={cls}>{row}</div>}
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}

/** Semicircle gauge, 0..100. Colour follows the thresholds (good, watch, bad) and the number is always written, so colour is never the only signal. */
export function Gauge({ value, label, note, good = 90, watch = 75 }: { value: number; label: string; note?: string; good?: number; watch?: number }) {
    const v = Math.max(0, Math.min(100, value));
    const R = 74;
    const len = Math.PI * R;
    const tone = v >= good ? 'var(--success)' : v >= watch ? 'var(--warning)' : 'var(--danger)';
    return (
        <div className="flex min-w-0 flex-col items-center">
            <svg viewBox="0 0 180 108" className="w-full max-w-[240px]" role="img" aria-label={`${label}: ${Math.round(v)}%`}>
                <path d="M 16 92 A 74 74 0 0 1 164 92" fill="none" stroke="var(--viz-grid)" strokeWidth="14" strokeLinecap="round" />
                <path d="M 16 92 A 74 74 0 0 1 164 92" fill="none" stroke={tone} strokeWidth="14" strokeLinecap="round" strokeDasharray={`${(v / 100) * len} ${len}`} />
                <text x="90" y="80" textAnchor="middle" fontSize="30" fontWeight="600" fill="var(--ink)" className="tabular-nums">{Math.round(v)}%</text>
                <text x="16" y="106" textAnchor="middle" fontSize="10" fill="var(--viz-ink)">0</text>
                <text x="164" y="106" textAnchor="middle" fontSize="10" fill="var(--viz-ink)">100</text>
            </svg>
            {note ? <p className="mt-1 text-center text-[13px] text-ink-3">{note}</p> : null}
        </div>
    );
}

/** Tiny line for a KPI tile. Decorative: the figure beside it carries the meaning. */
export function Sparkline({ values, color = 'var(--viz-2)' }: { values: number[]; color?: string }) {
    if (values.length < 2) return null;
    const W = 120;
    const H = 32;
    const max = Math.max(...values, 1);
    const pts = values.map((v, i) => `${((i / (values.length - 1)) * W).toFixed(1)},${(H - 3 - (v / max) * (H - 6)).toFixed(1)}`).join(' ');
    return (
        <svg viewBox={`0 0 ${W} ${H}`} className="h-8 w-full" aria-hidden preserveAspectRatio="none">
            <polygon points={`0,${H} ${pts} ${W},${H}`} fill={color} opacity="0.12" />
            <polyline points={pts} fill="none" stroke={color} strokeWidth="2" strokeLinejoin="round" strokeLinecap="round" vectorEffect="non-scaling-stroke" />
        </svg>
    );
}

/** One stacked horizontal bar (each segment links to its queue) plus a labelled list underneath. */
export function StackBar({ segments, format }: { segments: Slice[]; format: (v: number) => string }) {
    const sum = segments.reduce((a, s) => a + s.value, 0);
    return (
        <div className="min-w-0">
            <div className="flex h-5 w-full overflow-hidden rounded-full bg-active" role="img" aria-label={segments.map((s) => `${s.label} ${format(s.value)}`).join(', ')}>
                {segments.filter((s) => s.value > 0).map((s, i) => <span key={s.label} className="h-full border-e border-[var(--surface)] last:border-e-0" style={{ width: `${(s.value / (sum || 1)) * 100}%`, background: s.color ?? vizColor(i) }} title={`${s.label}: ${format(s.value)}`} />)}
            </div>
            <ul className="mt-3 grid grid-cols-1 gap-x-4 gap-y-1.5 text-[13px] min-[480px]:grid-cols-2 md:grid-cols-3">
                {segments.map((s, i) => {
                    const inner = (
                        <>
                            <span className="size-2.5 shrink-0 rounded-[3px]" style={{ background: s.color ?? vizColor(i) }} aria-hidden />
                            <span className="min-w-0 flex-1 truncate text-ink-2">{s.label}</span>
                            <span className="shrink-0 font-semibold tabular-nums text-ink">{format(s.value)}</span>
                        </>
                    );
                    return <li key={s.label} className="min-w-0">{s.href ? <Link href={s.href} className="flex min-w-0 items-center gap-2 rounded-md px-1.5 py-1 hover:bg-hover">{inner}</Link> : <div className="flex min-w-0 items-center gap-2 px-1.5 py-1">{inner}</div>}</li>;
                })}
            </ul>
        </div>
    );
}
