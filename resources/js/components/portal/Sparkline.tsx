import { useI18n } from '@/lib/i18n';

/** Tiny trend line for one parameter: earlier values then this one. The last dot is this result. Text alternative lists the values. */
export function Sparkline({ values, flagged }: { values: number[]; flagged: boolean }) {
    const { t } = useI18n();
    if (values.length < 2) return null;
    const w = 96;
    const h = 28;
    const min = Math.min(...values);
    const max = Math.max(...values);
    const span = max - min || 1;
    const pts: Array<[number, number]> = values.map((v, i) => [(i / (values.length - 1)) * (w - 8) + 4, h - 4 - ((v - min) / span) * (h - 8)]);
    const last: [number, number] = pts[pts.length - 1] ?? [0, 0];
    const a = values[values.length - 1] ?? 0;
    const b = values[values.length - 2] ?? 0;
    const dir = a > b ? 'up' : a < b ? 'down' : 'flat';
    const tone = flagged ? 'var(--danger)' : 'var(--accent)';
    return (
        <svg viewBox={`0 0 ${w} ${h}`} width={w} height={h} role="img" aria-label={`${t('pt.rep.trend')}: ${t(`pt.trend.${dir}`)}. ${t('pt.trend.aria', { values: values.join(', ') })}`} style={{ direction: 'ltr' }} className="shrink-0">
            <polyline points={pts.map((p) => p.join(',')).join(' ')} fill="none" stroke={tone} strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" opacity=".75" />
            <circle cx={last[0]} cy={last[1]} r="3.2" fill={tone} />
        </svg>
    );
}
