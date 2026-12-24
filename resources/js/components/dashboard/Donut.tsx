import { useState } from 'react';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

const vizColor = (i: number): string => `var(--viz-${(i % 6) + 1})`;

export interface Slice { label: string; value: number }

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
    const col = (i: number) => vizColor(i);
    return (
        <div className="flex min-w-0 flex-wrap items-center gap-x-6 gap-y-3">
            <svg viewBox="0 0 140 140" className="size-[148px] max-w-full shrink-0" role="img" aria-label={`${totalLabel}: ${total ?? format(sum)}. ${slices.map((s) => `${s.label} ${format(s.value)}`).join(', ')}`}>
                {arcs.map((a) => <path key={a.i} d={arcPath(70, 70, 64, 42, a.from, a.to)} fill={col(a.i)} opacity={active === null || active === a.i ? 1 : 0.35} stroke="var(--surface)" strokeWidth="1.5" onMouseEnter={() => setActive(a.i)} onMouseLeave={() => setActive(null)} />)}
                {arcs.length === 0 ? <circle cx="70" cy="70" r="53" fill="none" stroke="var(--viz-grid)" strokeWidth="22" /> : null}
                <text x="70" y="68" textAnchor="middle" fontSize="13.5" fontWeight="600" fill="var(--text)" className="tabular-nums">{active !== null ? (compact ?? format)(slices[active]?.value ?? 0) : (total ?? (compact ?? format)(sum))}</text>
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
                            <div className={cls}>{row}</div>
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}
